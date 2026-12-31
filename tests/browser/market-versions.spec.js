/**
 * What a site with a market has besides market pages, in the admin, on the
 * plain lab (German the main language, German (Austria) live at /at/ and
 * German (Switzerland) hidden, both showing German pages as market pages):
 *
 * - adapted versions: "Adapt…" in the block editor's panel opens its
 *   dialog and leads to the draft; the market page stays in place until the
 *   draft is published, and then the adapted version answers there. After
 *   the German original changed, Translations reads "Outdated · 2 parts"
 *   with "Adapted version", its chip reached with the keyboard, and What
 *   changed reads "Outdated · 2 parts" too, has
 *   "Edit by hand" as its primary action and nothing that updates; the
 *   parts are edited in side by side and the version is marked as up to
 *   date;
 * - the role of a version and of a page without versions, changed in the
 *   panel and through the confirm page of Translations: "Make it an adapted
 *   version" and back, "Keep only in German (Austria)" and "Allow other
 *   languages again";
 * - "Equivalent in other languages" in the panel: chosen with the search,
 *   changed and removed; the other post leads back;
 * - an author who may translate but not edit an administrator's posts is
 *   led from the panel to the page of such an equivalent, of the original
 *   of their own Austrian version and of the Austrian page that has the
 *   address of their own page in German (Austria), never to an edit screen
 *   that refuses them.
 *
 * All of it with the keyboard only and axe on every state. The classic
 * editor's box does the same with forms, without JavaScript. A site without
 * market details shows none of it.
 *
 * With SITECHORUS_BROWSER_SCREENSHOTS, at 390, 768 and 1440 px for both
 * administrators, each state checked with axe first: the Adapt dialog
 * (`editor-adapt-*`), an adapted version in its editor's panel
 * (`editor-panel-adapted-*`), its What changed (`changes-adapted-*`), the
 * roles and "Only in German (Austria)" on Translations
 * (`translations-roles-*`), the panel of a page kept only in German
 * (Austria) (`editor-panel-only-in-*`) and the equivalents section
 * (`editor-panel-equivalents-*`).
 */
const { test, expect: baseExpect } = require( '@playwright/test' );
const {
	WIDTHS,
	editorScenario,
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
	enterAndWait,
	leftOutForAxe,
	marketSite,
	postId,
	setUp,
	sharedAddress,
	showEditorPanel,
} = require( './market-site' );

test.describe.configure( { timeout: 480_000 } );

// After a save the panel reads the post again; on the lab's one-request-at-a-time
// PHP server that read waits for the WP-Cron request the save spawned.
const expect = baseExpect.configure( { timeout: 30_000 } );

const TRANSLATIONS = '/wp-admin/admin.php?page=sitechorus-translations';
const PANEL = '.sitechorus-editor-panel';
const DIALOG = '.sitechorus-editor-dialog';

// A guide whose second and third paragraph differ per country.
const GUIDE = [
	'Filterkaffee braucht einen gleichmäßigen, mittelfeinen Mahlgrad.',
	'In Deutschland kosten gute Handmühlen ab 60 Euro.',
	'Viele deutsche Händler liefern in zwei Tagen.',
];
const FOR_AUSTRIA = {
	[ GUIDE[ 1 ] ]: 'In Österreich kosten gute Handmühlen ab 65 Euro.',
	[ GUIDE[ 2 ] ]: 'Viele österreichische Händler liefern in drei Tagen.',
};

// The plain lab as seeded for the next spec.
test.afterAll( () => resetPlainLab() );

/**
 * A value for a line of PHP, whatever characters it holds.
 *
 * @param {*} value Anything JSON can hold.
 * @return {string} PHP expression.
 */
function php( value ) {
	const json = Buffer.from( JSON.stringify( value ) ).toString( 'base64' );
	return `json_decode( base64_decode( '${ json }' ), true )`;
}

/**
 * A published page or post of the plain lab, written in a language.
 *
 * @param {string}   type       Post type.
 * @param {string}   edition    Language ID.
 * @param {string}   title      Title.
 * @param {string[]} paragraphs Paragraphs.
 * @return {number} ID.
 */
function write( type, edition, title, paragraphs ) {
	const post = {
		post_type: type,
		post_title: title,
		post_status: 'publish',
		post_author: 1,
		post_content: paragraphs
			.map(
				( text ) =>
					`<!-- wp:paragraph --><p>${ text }</p><!-- /wp:paragraph -->`
			)
			.join( '' ),
	};
	const lines = labWp( 'plain', [
		'eval',
		`echo SiteChorus\\Editions\\EditionContext::creating_in( ${ php(
			edition
		) }, static fn () => wp_insert_post( wp_slash( ${ php( post ) } ) ) );`,
	] )
		.trim()
		.split( '\n' );
	return Number( lines[ lines.length - 1 ] );
}

/**
 * Replaces texts in a post's content, as its author would in the editor.
 *
 * @param {number} id      Post ID.
 * @param {Object} changes New text by old text.
 */
function rewrite( id, changes ) {
	labWp( 'plain', [
		'eval',
		`wp_update_post( wp_slash( array( 'ID' => ${ Number(
			id
		) }, 'post_content' => strtr( get_post( ${ Number(
			id
		) } )->post_content, ${ php( changes ) } ) ) ) );`,
	] );
}

/**
 * A guide in German and its adapted version in German (Austria), published
 * with the Austrian texts.
 *
 * @return {{guide: number, adapted: number}} IDs.
 */
function adaptedGuide() {
	const guide = write( 'page', 'de', 'Mühlen für Filterkaffee', GUIDE );
	const adapted = JSON.parse(
		labWp( 'plain', [
			'sitechorus',
			'adapt',
			String( guide ),
			'--edition=de-at',
		] )
	).post_id;
	rewrite( adapted, FOR_AUSTRIA );
	labWp( 'plain', [
		'post',
		'update',
		String( adapted ),
		'--post_status=publish',
	] );
	return { guide, adapted };
}

/**
 * The German guide's author adds a sentence to the paragraphs about prices
 * and delivery.
 *
 * @param {number} guide Post ID.
 * @param {string} more  The sentence.
 */
function changeGuide( guide, more = 'Stand: Dezember.' ) {
	rewrite( guide, {
		'Euro.': `Euro. ${ more }`,
		'Tagen.': `Tagen. ${ more }`,
	} );
}

/**
 * The role of a post, as stored; empty for none.
 *
 * @param {number} id Post ID.
 * @return {string} Role.
 */
function roleOf( id ) {
	return labWp( 'plain', [
		'eval',
		`echo get_post_meta( ${ Number( id ) }, '_sitechorus_role', true );`,
	] ).trim();
}

/**
 * The equivalents of a post, as stored.
 *
 * @param {number} id Post ID.
 * @return {Object<string, number>} Post ID by language.
 */
function equivalentsOf( id ) {
	return JSON.parse(
		labWp( 'plain', [
			'eval',
			`echo wp_json_encode( (object) array_filter( (array) get_post_meta( ${ Number(
				id
			) }, '_sitechorus_equivalents', true ) ) );`,
		] )
	);
}

/**
 * The edit screen of a post.
 *
 * @param {number} id Post ID.
 * @return {string} Address.
 */
function editScreen( id ) {
	return site( 'plain' ).at( `/wp-admin/post.php?post=${ id }&action=edit` );
}

/**
 * Logs in to the plain lab as a user the test made, as `logIn()` does for
 * the seeded administrators: WordPress moves the focus to the username
 * shortly after its login page loaded, so both fields are read back.
 *
 * @param {import('@playwright/test').Page} page     Page.
 * @param {string}                          login    Username.
 * @param {string}                          password Password.
 */
async function logInAs( page, login, password ) {
	await page.goto( site( 'plain' ).at( '/wp-login.php' ) );
	const name = page.locator( '#user_login' );
	const secret = page.locator( '#user_pass' );
	await expect( async () => {
		await name.fill( login );
		await secret.fill( password );
		await expect( name ).toHaveValue( login, { timeout: 1_000 } );
		await expect( secret ).toHaveValue( password, { timeout: 1_000 } );
	} ).toPass( { timeout: 30_000 } );
	await Promise.all( [
		page.waitForURL( /\/wp-admin\//, { timeout: 60_000 } ),
		secret.press( 'Enter' ),
	] );
}

/**
 * The public address of a post, without the lab's host, and its slug.
 *
 * @param {number} id Post ID.
 * @return {RegExp} Pattern that ends with the post's slug.
 */
function publicAddress( id ) {
	const slug = labWp( 'plain', [
		'post',
		'get',
		String( id ),
		'--field=post_name',
	] ).trim();
	return new RegExp( `^http://[^/]+/(?:at/)?${ slug }/$` );
}

/**
 * Opens a post in the block editor and shows its Translations panel.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {number}                          id   Post ID.
 * @return {Promise<import('@playwright/test').Locator>} The panel.
 */
async function openPanel( page, id ) {
	// The other administrator would find the page locked.
	labWp( 'plain', [
		'eval',
		`delete_post_meta( ${ Number( id ) }, '_edit_lock' );`,
	] );
	await page.goto( editScreen( id ) );
	await expect(
		page.locator( 'iframe[name="editor-canvas"]' )
	).toBeVisible();
	return showEditorPanel( page );
}

/**
 * A language's row in a panel or in its equivalents section.
 *
 * @param {import('@playwright/test').Locator} scope   Panel or section.
 * @param {string}                             edition Language ID.
 * @return {import('@playwright/test').Locator} The row.
 */
function panelRow( scope, edition ) {
	return scope.locator(
		`.sitechorus-editor-panel__row[data-edition="${ edition }"]`
	);
}

/**
 * A row of Translations, and its cell in a language.
 *
 * @param {import('@playwright/test').Page} page    Page.
 * @param {number}                          id      The row's post.
 * @param {string}                          edition Language ID.
 * @return {{row: import('@playwright/test').Locator, cell: import('@playwright/test').Locator}} Both.
 */
function listed( page, id, edition ) {
	const row = page.locator( `tr[data-sitechorus-row="post:${ id }"]` );
	return {
		row,
		cell: row.locator( `[data-sitechorus-chip="${ edition }"]` ),
	};
}

/**
 * What a visitor without a login gets.
 *
 * @param {import('@playwright/test').Browser} browser Browser.
 * @param {string}                             address Address.
 * @return {Promise<string>} The page, which answered 200.
 */
async function visit( browser, address ) {
	const context = await browser.newContext();
	try {
		const answer = await context.request.get( address );
		expect( answer.status(), address ).toBe( 200 );
		return await answer.text();
	} finally {
		await context.close();
	}
}

/**
 * Runs axe on the panel's open dialog once it has faded in and its buttons
 * have the colours of their state, which change with a short transition.
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {string[]}                        except Selectors inside it axe leaves out.
 */
async function expectAccessibleDialog( page, except = [] ) {
	await page.locator( DIALOG ).evaluate( ( frame ) =>
		Promise.all(
			frame
				.getAnimations( { subtree: true } )
				// One that ends early, because the state changed again, rejects.
				.map( ( animation ) => animation.finished.catch( () => {} ) )
		)
	);
	await expectAccessible( page, DIALOG, except );
}

/**
 * Takes a state's screenshots for both administrators at every width, with
 * axe first.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          name  File name without the administrator and the width.
 * @param {Function}                        show  Opens the state.
 * @param {Function}                        check Checks it with axe: ( selectors to leave out ).
 */
async function shoot( page, name, show, check ) {
	if ( ! screenshotsWanted() ) {
		return;
	}
	for ( const who of [ 'default', 'dark' ] ) {
		await page.context().clearCookies();
		await logIn( page, 'plain', who );
		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await show();
			await check( leftOutForAxe( who ) );
			await screenshot( page, `${ name }-${ who }-${ width }` );
		}
	}
	await page.setViewportSize( { width: 1440, height: 900 } );
}

test.describe( 'A site with a market', () => {
	test( 'a market page is adapted from the editor panel, and stays in place until the draft is published, with the keyboard only', async ( {
		page,
		browser,
	} ) => {
		marketSite();
		const guide = write( 'page', 'de', 'Mühlen für Filterkaffee', GUIDE );
		quietBlockEditor( 'plain' );
		await logIn( page, 'plain' );

		const panel = await openPanel( page, guide );
		const austrian = panelRow( panel, 'de-at' );
		await expect( austrian.locator( '.sc-chip--info' ) ).toHaveText(
			'Market page'
		);
		const address = await austrian
			.getByRole( 'link', { name: 'View in German (Austria)' } )
			.getAttribute( 'href' );
		expect( address ).toMatch( /\/at\/muehlen-fuer-filterkaffee\/$/ );
		await expectAccessible( page, PANEL );

		// The dialog says what the copy does; Escape leads back to its button.
		const adapt = austrian.getByRole( 'button', {
			name: 'Adapt… for German (Austria)',
		} );
		await tabTo( page, adapt, 250 );
		await page.keyboard.press( 'Enter' );
		const dialog = page.getByRole( 'dialog', {
			name: 'Adapt for German (Austria)?',
		} );
		await expect( dialog ).toContainText(
			'Make a draft adapted version of "Mühlen für Filterkaffee" for German (Austria).'
		);
		await expect( dialog ).toContainText(
			'Changes of the German page will show on What changed, but nothing updates it automatically.'
		);
		await expectAccessibleDialog( page );
		await page.keyboard.press( 'Escape' );
		await expect( dialog ).toHaveCount( 0 );
		await expect( adapt ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( dialog ).toContainText( 'Make a draft adapted version' );
		await tabTo(
			page,
			dialog.getByRole( 'button', { name: 'Make a draft' } ),
			10
		);
		await enterAndWait(
			page,
			( url ) =>
				url.searchParams.has( 'post' ) &&
				url.searchParams.get( 'post' ) !== String( guide )
		);

		// The draft opens in its editor.
		const adapted = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		expect( roleOf( adapted ) ).toBe( 'adaptation' );
		await expect(
			page.locator( 'iframe[name="editor-canvas"]' )
		).toBeVisible();
		const own = await showEditorPanel( page );
		await expect(
			own.locator( '.sitechorus-editor-panel__language' )
		).toContainText( 'German (Austria)' );
		await expect(
			own.locator( '.sitechorus-editor-panel__role' ).first()
		).toHaveText( 'Adapted version' );
		await expectAccessible( page, PANEL );

		// Visitors keep the market page until the draft is published.
		expect( await visit( browser, address ) ).toContain( GUIDE[ 1 ] );
		rewrite( adapted, FOR_AUSTRIA );
		expect( await visit( browser, address ) ).toContain( GUIDE[ 1 ] );
		labWp( 'plain', [
			'post',
			'update',
			String( adapted ),
			'--post_status=publish',
		] );
		const published = await visit( browser, address );
		expect( published ).toContain( FOR_AUSTRIA[ GUIDE[ 1 ] ] );
		expect( published ).not.toContain( GUIDE[ 1 ] );
		expect( published ).toContain( `hreflang="de-AT" href="${ address }"` );

		// The German page's panel names it; nothing is left to adapt there.
		const german = await openPanel( page, guide );
		const row = panelRow( german, 'de-at' );
		await expect( row.locator( '.sc-chip' ) ).toHaveText( 'Up to date' );
		await expect(
			row.locator( '.sitechorus-editor-panel__role' )
		).toHaveText( 'Adapted version' );
		await expect(
			row.getByRole( 'button', { name: /^Adapt/ } )
		).toHaveCount( 0 );
		await expectAccessible( page, PANEL );

		const about = postId( 'page', 'About the journal' );
		await shoot(
			page,
			'editor-adapt',
			async () => {
				const shown = await openPanel( page, about );
				await panelRow( shown, 'de-at' )
					.getByRole( 'button', { name: /^Adapt/ } )
					.click();
				await expect( dialog ).toContainText(
					'Make a draft adapted version'
				);
			},
			( except ) => expectAccessibleDialog( page, except )
		);
		await shoot(
			page,
			'editor-panel-adapted',
			() => openPanel( page, adapted ),
			( except ) => expectAccessible( page, PANEL, except )
		);
	} );

	test( 'an adapted version whose original changed is left to the person: Edit by hand on What changed, then Mark as up to date, with the keyboard only', async ( {
		page,
	} ) => {
		marketSite();
		const { guide, adapted } = adaptedGuide();
		changeGuide( guide );
		await logIn( page, 'plain' );
		await page.goto(
			site( 'plain' ).at( `${ TRANSLATIONS }&edition=de-at` )
		);
		const { row, cell } = listed( page, guide, 'de-at' );
		const chip = cell.locator( '.sc-chip' );
		// The chip counts the changed parts, as What changed does; screen-reader text follows.
		await expect( chip ).toHaveText( /^Outdated · 2 parts\b/ );
		await expect( cell.locator( '.sc-role' ) ).toHaveText(
			'Adapted version'
		);
		// Runs leave it alone, so the row offers no "Update" and no new translation.
		await expect(
			row.getByRole( 'link', { name: /^(Update|Translate)/ } )
		).toHaveCount( 0 );
		await expect(
			row.getByRole( 'button', { name: /^(Update|Translate)/ } )
		).toHaveCount( 0 );
		await expectAccessibleAdmin( page );

		// What changed: both parts, and the way to change them by hand.
		await tabTo( page, chip, 400 );
		await enterAndWait( page, /page=sitechorus-changes/ );
		await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
			'Outdated · 2 parts'
		);
		await expect( page.locator( '.sc-change' ) ).toHaveCount( 2 );
		const actions = page.locator( '.sc-head .button-primary' );
		await expect( actions ).toHaveText( 'Edit by hand' );
		await expect(
			page.locator( '.wrap.sitechorus-admin' ).getByText( /^Update \d/ )
		).toHaveCount( 0 );
		await expect( page.locator( '.wrap.sitechorus-admin' ) ).toContainText(
			'Runs leave adapted versions to you.'
		);
		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await expectAccessibleAdmin( page );
		}
		await page.setViewportSize( { width: 1440, height: 900 } );

		// Side by side shows the changed parts; one is written anew in place.
		await tabTo( page, actions, 150 );
		await enterAndWait( page, /page=sitechorus-compare.*filter=changed/ );
		await expect( page.locator( '.sc-intro' ).first() ).toContainText(
			'Adapted by hand on'
		);
		const part = page.locator( '[data-sitechorus-part]', {
			hasText: FOR_AUSTRIA[ GUIDE[ 1 ] ],
		} );
		await expect( page.locator( '[data-sitechorus-part]' ) ).toHaveCount(
			2
		);
		await expectAccessibleAdmin( page );
		await tabTo( page, part.locator( 'summary' ).first(), 150 );
		await page.keyboard.press( 'Enter' );
		const editor = page.locator(
			'details[data-sitechorus-editor][open] textarea'
		);
		await expect( editor ).toBeFocused();
		await page.keyboard.press( 'ControlOrMeta+A' );
		await page.keyboard.type( 'In Österreich kosten sie ab 75 Euro.' );
		await page.keyboard.press( 'Control+Enter' );
		await expect( page.locator( '[data-sitechorus-live]' ) ).toContainText(
			'Saved.'
		);
		expect(
			labWp( 'plain', [
				'post',
				'get',
				String( adapted ),
				'--field=post_content',
			] )
		).toContain( 'In Österreich kosten sie ab 75 Euro.' );
		await expectAccessibleAdmin( page );

		// The delivery paragraph stays as it is: marked as up to date.
		await page.goto(
			site( 'plain' ).at(
				`/wp-admin/admin.php?page=sitechorus-changes&kind=post&id=${ guide }&edition=de-at`
			)
		);
		await tabTo(
			page,
			page
				.locator( '.sc-head' )
				.getByRole( 'link', { name: 'Mark as up to date' } ),
			150
		);
		await page.keyboard.press( 'Enter' );
		const confirm = page.getByRole( 'button', {
			name: 'Mark as up to date',
		} );
		await expect( confirm ).toBeVisible();
		await expectAccessibleAdmin( page );
		await tabTo( page, confirm, 30 );
		await page.keyboard.press( 'Enter' );
		await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText(
			'Up to date'
		);
		await expectAccessibleAdmin( page );

		changeGuide( guide, 'Neu geprüft.' );
		await shoot(
			page,
			'changes-adapted',
			async () => {
				await page.goto(
					site( 'plain' ).at(
						`/wp-admin/admin.php?page=sitechorus-changes&kind=post&id=${ guide }&edition=de-at`
					)
				);
				await expect( page.locator( '.sc-change' ) ).toHaveCount( 2 );
			},
			( except ) => expectAccessibleAdmin( page, except )
		);
	} );

	test( 'a version changes between a translation and an adapted version, and a page is kept only in its language and offered to others again, with the keyboard only', async ( {
		page,
	} ) => {
		const ids = marketSite();
		const imprint = write( 'page', 'de-at', 'Impressum für Österreich', [
			'Verantwortlich für Österreich.',
		] );
		const austrianRye = postId(
			'post',
			'Roggenbrot mit langsamem Sauerteig'
		);
		quietBlockEditor( 'plain' );
		await logIn( page, 'plain' );

		// A translation, in its own editor: "More" turns it and back.
		let panel = await openPanel( page, austrianRye );
		const own = panel.locator( '.sitechorus-editor-panel__language' );
		const more = panel.locator( 'details', {
			has: page.locator( '[data-sitechorus-role]' ),
		} );
		const turn = panel.locator( '[data-sitechorus-role]' );
		await expect( own ).not.toContainText( 'Adapted version' );
		await tabTo( page, more.locator( '> summary' ), 250 );
		await page.keyboard.press( 'Enter' );
		await expect( turn ).toHaveText( 'Make it an adapted version' );
		await expectAccessible( page, PANEL );
		await tabTo( page, turn, 5 );
		await page.keyboard.press( 'Enter' );
		await expect( turn ).toHaveText( 'Make it a translation' );
		await expect( turn ).toBeFocused();
		await expect( panel ).toContainText(
			'Made the German (Austria) version of "Rye bread with a slow starter" an adapted version. Runs no longer update it.'
		);
		await expect( panel ).toContainText( 'Adapted version' );
		expect( roleOf( austrianRye ) ).toBe( 'adaptation' );
		await expectAccessible( page, PANEL );
		await page.keyboard.press( 'Enter' );
		await expect( turn ).toHaveText( 'Make it an adapted version' );
		await expect( panel ).toContainText( 'Made it a translation again.' );
		expect( roleOf( austrianRye ) ).toBe( 'translation' );

		// A page without versions: kept only in German (Austria).
		panel = await openPanel( page, imprint );
		await tabTo( page, more.locator( '> summary' ), 250 );
		await page.keyboard.press( 'Enter' );
		await expect( turn ).toHaveText( 'Keep only in German (Austria)' );
		await tabTo( page, turn, 5 );
		await page.keyboard.press( 'Enter' );
		await expect( turn ).toHaveText( 'Allow other languages again' );
		await expect( turn ).toBeFocused();
		await expect(
			panel
				.getByText( 'Only in German (Austria)', { exact: true } )
				.first()
		).toBeVisible();
		expect( roleOf( imprint ) ).toBe( 'market_only' );
		await expectAccessible( page, PANEL );

		// The long chip stays beside the row's button in the narrow sidebar.
		const germanRow = panelRow( panel, 'de' );
		const longChip = await germanRow.locator( '.sc-chip' ).boundingBox();
		const translate = await germanRow
			.locator( '.sitechorus-editor-panel__action' )
			.boundingBox();
		expect( longChip.x + longChip.width ).toBeLessThanOrEqual(
			translate.x
		);

		// Translations says it in the other languages, and takes it back through the confirm page.
		await page.goto( site( 'plain' ).at( TRANSLATIONS ) );
		const listedImprint = listed( page, imprint, 'de-ch' );
		const only = listedImprint.cell.locator( '.sc-chip' );
		await expect( only ).toHaveClass( /sc-chip--dashed/ );
		await expect( only ).toContainText( 'Only in German (Austria)' );
		await expectAccessibleAdmin( page );
		await listedImprint.row.hover();
		await tabTo(
			page,
			listedImprint.row.getByRole( 'link', {
				name: /^Allow other languages again/,
			} ),
			600
		);
		await page.keyboard.press( 'Enter' );
		const allow = page.getByRole( 'button', {
			name: 'Allow other languages again',
		} );
		await expect( allow ).toBeVisible();
		await expectAccessibleAdmin( page );
		await tabTo( page, allow, 30 );
		await enterAndWait( page, /notice=role/ );
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'"Impressum für Österreich" is no longer only in German (Austria).'
		);
		expect( roleOf( imprint ) ).toBe( '' );
		await expectAccessibleAdmin( page );

		if ( screenshotsWanted() ) {
			// One row of each kind: an adapted version, a translation, a page only in German (Austria).
			const { guide } = adaptedGuide();
			changeGuide( guide );
			labWp( 'plain', [
				'sitechorus',
				'set-role',
				String( imprint ),
				'market_only',
			] );
			expect( ids.rye ).toBeGreaterThan( 0 );
			await shoot(
				page,
				'translations-roles',
				async () => {
					await page.goto( site( 'plain' ).at( TRANSLATIONS ) );
					await expect( only ).toBeVisible();
					await listed(
						page,
						guide,
						'de-at'
					).row.scrollIntoViewIfNeeded();
				},
				( except ) => expectAccessibleAdmin( page, except )
			);
			await shoot(
				page,
				'editor-panel-only-in',
				() => openPanel( page, imprint ),
				( except ) => expectAccessible( page, PANEL, except )
			);
		}
	} );

	test( 'an equivalent is chosen, changed and removed in the editor panel, and the other post leads back, with the keyboard only', async ( {
		page,
	} ) => {
		marketSite();
		const german = write( 'post', 'de', 'Händler A im Test', [
			'Ein erfundener deutscher Händler.',
		] );
		const austrian = write( 'post', 'de-at', 'Händler B im Test', [
			'Ein erfundenes Wiener Fachgeschäft.',
		] );
		const other = write( 'post', 'de-at', 'Händler C im Test', [
			'Ein erfundener Grazer Versand.',
		] );
		quietBlockEditor( 'plain' );
		await logIn( page, 'plain' );

		const panel = await openPanel( page, german );
		const section = panel.locator( 'details', {
			has: page.getByText( 'Equivalent in other languages' ),
		} );
		await expect( section ).not.toHaveAttribute( 'open', /.*/ );
		await tabTo( page, section.locator( '> summary' ), 250 );
		await page.keyboard.press( 'Enter' );
		const row = panelRow( section, 'de-at' );
		const choose = row.getByRole( 'button', {
			name: 'Choose… the equivalent in German (Austria)',
		} );
		await expect( choose ).toBeVisible();
		await expectAccessible( page, PANEL );

		// The search lists posts of German (Austria); Escape leads back.
		await tabTo( page, choose, 10 );
		await page.keyboard.press( 'Enter' );
		const dialog = page.getByRole( 'dialog', {
			name: 'Choose the equivalent in German (Austria)',
		} );
		await expect(
			dialog.getByRole( 'button', { name: 'Händler B im Test' } )
		).toBeVisible();
		await expect(
			dialog.getByRole( 'button', { name: 'Händler A im Test' } )
		).toHaveCount( 0 );
		await expectAccessibleDialog( page );
		await page.keyboard.press( 'Escape' );
		await expect( choose ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await tabTo( page, dialog.getByRole( 'searchbox' ), 10 );
		await page.keyboard.type( 'Händler B' );
		await expect(
			dialog.getByRole( 'button', { name: 'Händler C im Test' } )
		).toHaveCount( 0 );
		await tabTo(
			page,
			dialog.getByRole( 'button', { name: 'Händler B im Test' } ),
			10
		);
		await page.keyboard.press( 'Enter' );

		// The line names the post, and the focus stays on it.
		const change = row.getByRole( 'button', {
			name: 'Change the equivalent in German (Austria)',
		} );
		await expect( change ).toBeFocused();
		await expect( dialog ).toHaveCount( 0 );
		await expect(
			row.getByRole( 'link', { name: 'Händler B im Test' } )
		).toHaveAttribute( 'href', new RegExp( `post=${ austrian }\\b` ) );
		await expect( section ).toContainText(
			'Set "Händler B im Test" as the equivalent of "Händler A im Test" in German (Austria).'
		);
		expect( equivalentsOf( german ) ).toEqual( { 'de-at': austrian } );
		expect( equivalentsOf( austrian ) ).toEqual( { de: german } );
		await expectAccessible( page, PANEL );

		// Another one takes its place, and the first no longer leads back.
		await page.keyboard.press( 'Enter' );
		await tabTo(
			page,
			dialog.getByRole( 'button', { name: 'Händler C im Test' } ),
			10
		);
		await page.keyboard.press( 'Enter' );
		await expect(
			row.getByRole( 'link', { name: 'Händler C im Test' } )
		).toBeVisible();
		expect( equivalentsOf( austrian ) ).toEqual( {} );
		expect( equivalentsOf( other ) ).toEqual( { de: german } );

		await shoot(
			page,
			'editor-panel-equivalents',
			async () => {
				await openPanel( page, german );
				await expect( section ).toHaveAttribute( 'open', /.*/ );
				await section.scrollIntoViewIfNeeded();
			},
			( except ) => expectAccessible( page, PANEL, except )
		);

		if ( screenshotsWanted() ) {
			await page.context().clearCookies();
			await logIn( page, 'plain' );
		}
		await openPanel( page, german );
		await tabTo(
			page,
			row.getByRole( 'button', {
				name: 'Remove the equivalent in German (Austria)',
			} ),
			250
		);
		await page.keyboard.press( 'Enter' );
		await expect( choose ).toBeFocused();
		await expect( section ).toContainText(
			'Removed the equivalent of "Händler A im Test" in German (Austria).'
		);
		expect( equivalentsOf( german ) ).toEqual( {} );
		expect( equivalentsOf( other ) ).toEqual( {} );
		await expectAccessible( page, PANEL );
	} );

	test( "an author is led to the page of an equivalent, an original and the page that has their page's address, none of which they may edit, with the keyboard only", async ( {
		page,
	} ) => {
		const { rye } = marketSite();
		const roggenbrot = postId(
			'post',
			'Roggenbrot mit langsamem Sauerteig'
		);
		const german = write( 'post', 'de', 'Händler A im Test', [
			'Ein erfundener deutscher Händler.',
		] );
		const austrian = write( 'post', 'de-at', 'Händler B im Test', [
			'Ein erfundenes Wiener Fachgeschäft.',
		] );
		labWp( 'plain', [
			'sitechorus',
			'equivalents',
			'set',
			String( german ),
			`de-at=${ austrian }`,
		] );
		// An author who may translate: their own posts open in the editor, an administrator's do not.
		const author = labWp( 'plain', [
			'user',
			'create',
			'autorin',
			'autorin@lab.invalid',
			'--role=author',
			'--user_pass=password',
			'--porcelain',
		] ).trim();
		labWp( 'plain', [ 'user', 'add-cap', author, 'sitechorus_translate' ] );
		for ( const id of [ german, roggenbrot ] ) {
			labWp( 'plain', [
				'post',
				'update',
				String( id ),
				`--post_author=${ author }`,
			] );
		}
		labWp( 'plain', [
			'eval',
			`update_user_meta( ${ Number(
				author
			) }, $GLOBALS['wpdb']->get_blog_prefix() . 'persisted_preferences', array( 'core/edit-post' => array( 'welcomeGuide' => false ), 'core' => array( 'welcomeGuide' => false ), '_modified' => gmdate( 'c' ) ) );`,
		] );
		await logInAs( page, 'autorin', 'password' );

		// The equivalent is an administrator's post: its name leads to its page, not to an edit screen that refuses.
		const panel = await openPanel( page, german );
		const section = panel.locator( 'details', {
			has: page.getByText( 'Equivalent in other languages' ),
		} );
		// It is open, as an equivalent is set.
		await expect( section ).toHaveAttribute( 'open', /.*/ );
		const equivalent = panelRow( section, 'de-at' ).getByRole( 'link', {
			name: 'Händler B im Test',
		} );
		await expect( equivalent ).toHaveAttribute(
			'href',
			publicAddress( austrian )
		);
		await expectAccessible( page, PANEL );
		await tabTo( page, equivalent, 50 );
		await Promise.all( [
			page.waitForURL( publicAddress( austrian ) ),
			page.keyboard.press( 'Enter' ),
		] );

		// The original of the author's own Austrian version is an administrator's post too.
		const own = await openPanel( page, roggenbrot );
		const original = own.getByRole( 'link', {
			name: 'Original',
			exact: true,
		} );
		await expect( original ).toHaveAttribute(
			'href',
			publicAddress( rye )
		);
		await expectAccessible( page, PANEL );
		await tabTo( page, original, 250 );
		await Promise.all( [
			page.waitForURL( publicAddress( rye ) ),
			page.keyboard.press( 'Enter' ),
		] );

		// Their own page is not in German (Austria), because an administrator's Austrian page has its address there: "Open" leads to that page's own page.
		const shared = sharedAddress();
		for ( const cap of [ 'edit_pages', 'edit_published_pages' ] ) {
			labWp( 'plain', [ 'user', 'add-cap', author, cap ] );
		}
		labWp( 'plain', [
			'post',
			'update',
			String( shared.german ),
			`--post_author=${ author }`,
		] );
		const blocked = panelRow(
			await openPanel( page, shared.german ),
			'de-at'
		);
		await expect(
			blocked.locator( '.sitechorus-editor-panel__reason' )
		).toHaveText(
			'"Opening hours in Vienna" has this address in German (Austria).'
		);
		const holder = blocked.getByRole( 'link', {
			name: 'Open "Opening hours in Vienna"',
		} );
		await expect( holder ).toHaveAttribute(
			'href',
			publicAddress( shared.austrian )
		);
		await expectAccessible( page, PANEL );
		await tabTo( page, holder, 250 );
		await Promise.all( [
			page.waitForURL( publicAddress( shared.austrian ) ),
			page.keyboard.press( 'Enter' ),
		] );
	} );
} );

test( 'a site without market details offers no adapted versions, no page kept in one language and no equivalents', async ( {
	page,
} ) => {
	setUp( [ 'en', '--language=en', '--locale=en_US', '--name=English' ] );
	const about = postId( 'page', 'About the journal' );
	const rye = postId( 'post', 'Rye bread with a slow starter' );
	const english = write( 'post', 'en', 'Rye bread, in English', [
		'Bread.',
	] );
	labWp( 'plain', [
		'sitechorus',
		'link',
		'post',
		String( rye ),
		`${ english }:en`,
	] );
	quietBlockEditor( 'plain' );
	await logIn( page, 'plain' );
	const offered =
		/Adapt|adapted version|Keep only in|Allow other languages|Equivalent/;

	for ( const id of [ about, rye, english ] ) {
		const panel = await openPanel( page, id );
		await expect( panel ).not.toContainText( offered );
	}

	await page.goto( site( 'plain' ).at( TRANSLATIONS ) );
	await expect(
		page.locator( `tr[data-sitechorus-row="post:${ about }"]` )
	).toBeVisible();
	await expect( page.locator( '.wrap.sitechorus-admin' ) ).not.toContainText(
		offered
	);

	for ( const id of [ about, rye, english ] ) {
		editorScenario( 'plain', 'classic', id );
		await page.goto( editScreen( id ) );
		const box = page.locator( '#sitechorus-translations' );
		await expect( box ).toBeVisible();
		await expect( box ).not.toContainText( offered );
	}
} );

test.describe( 'Without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test( 'the classic editor box adapts a page, changes roles and sets equivalents with its forms', async ( {
		page,
	} ) => {
		const ids = marketSite();
		const german = write( 'post', 'de', 'Händler A im Test', [
			'Ein erfundener deutscher Händler.',
		] );
		const austrian = write( 'post', 'de-at', 'Händler B im Test', [
			'Ein erfundenes Wiener Fachgeschäft.',
		] );
		for ( const id of [ german, austrian, ids.about ] ) {
			editorScenario( 'plain', 'classic', id );
		}
		await logIn( page, 'plain' );
		const box = page.locator( '#sitechorus-translations' );
		const said = page.locator( '.sitechorus-notice' );
		const equivalents = box.locator( 'details.sc-box-equivalents' );
		const more = box.locator( 'details.sc-box-role' );

		// An equivalent: the section, then "Choose…", then its form.
		await page.goto( editScreen( german ) );
		await expect( equivalents ).not.toHaveAttribute( 'open', /.*/ );
		await equivalents.locator( '> summary' ).click();
		const row = equivalents.locator( 'li', {
			hasText: 'German (Austria)',
		} );
		await row.locator( 'details.sc-box-choose > summary' ).click();
		await expectAccessibleWithoutScripts( page, [
			'#sitechorus-translations',
		] );
		await row
			.getByLabel( 'Page in German (Austria)' )
			.selectOption( String( austrian ) );
		await row.getByRole( 'button', { name: 'Use this post' } ).click();
		await expect( said ).toContainText(
			'Set "Händler B im Test" as the equivalent of "Händler A im Test" in German (Austria).'
		);
		expect( equivalentsOf( german ) ).toEqual( { 'de-at': austrian } );
		expect( equivalentsOf( austrian ) ).toEqual( { de: german } );
		await expect( equivalents ).toHaveAttribute( 'open', /.*/ );
		await expect(
			row.getByRole( 'link', { name: 'Händler B im Test' } )
		).toBeVisible();
		await expectAccessibleWithoutScripts( page, [
			'#sitechorus-translations',
		] );

		// The other post leads back, and is kept only in German (Austria).
		await page.goto( editScreen( austrian ) );
		await expect(
			equivalents.getByRole( 'link', { name: 'Händler A im Test' } )
		).toBeVisible();
		await more.locator( '> summary' ).click();
		await more
			.getByRole( 'button', { name: 'Keep only in German (Austria)' } )
			.click();
		await expect( said ).toContainText(
			'"Händler B im Test" is only in German (Austria) now.'
		);
		expect( roleOf( austrian ) ).toBe( 'market_only' );
		await expect( box ).toContainText( 'Only in German (Austria)' );
		await expectAccessibleWithoutScripts( page, [
			'#sitechorus-translations',
		] );
		await more.locator( '> summary' ).click();
		await more
			.getByRole( 'button', { name: 'Allow other languages again' } )
			.click();
		await expect( said ).toContainText(
			'"Händler B im Test" is no longer only in German (Austria).'
		);
		expect( roleOf( austrian ) ).toBe( '' );

		await page.goto( editScreen( german ) );
		await equivalents
			.getByRole( 'button', {
				name: 'Remove the equivalent in German (Austria)',
			} )
			.click();
		await expect( said ).toContainText(
			'Removed the equivalent of "Händler A im Test" in German (Austria).'
		);
		expect( equivalentsOf( german ) ).toEqual( {} );
		expect( equivalentsOf( austrian ) ).toEqual( {} );

		// A market page: "Adapt…" opens the dialog's page, whose form makes the draft.
		await page.goto( editScreen( ids.about ) );
		await box
			.getByRole( 'link', { name: 'Adapt… for German (Austria)' } )
			.click();
		await expect(
			page
				.getByRole( 'heading', { name: 'Adapt for German (Austria)?' } )
				.first()
		).toBeVisible();
		await expectAccessibleWithoutScripts( page, [
			'.wrap.sitechorus-admin',
		] );
		await Promise.all( [
			page.waitForURL( /post\.php/ ),
			page.getByRole( 'button', { name: 'Make a draft' } ).click(),
		] );
		const adapted = Number(
			new URL( page.url() ).searchParams.get( 'post' )
		);
		expect( adapted ).not.toBe( ids.about );
		expect( roleOf( adapted ) ).toBe( 'adaptation' );

		// In its own box, the version becomes a translation and an adapted version again.
		editorScenario( 'plain', 'classic', adapted );
		await page.goto( editScreen( adapted ) );
		await expect( box ).toContainText( 'Adapted version' );
		const linked = box.locator( 'details.sc-box-unlink' );
		await linked.locator( '> summary' ).click();
		await expectAccessibleWithoutScripts( page, [
			'#sitechorus-translations',
		] );
		await linked
			.getByRole( 'button', { name: 'Make it a translation' } )
			.click();
		await expect( said ).toContainText( 'Made it a translation again.' );
		expect( roleOf( adapted ) ).toBe( 'translation' );
		await linked.locator( '> summary' ).click();
		await linked
			.getByRole( 'button', { name: 'Make it an adapted version' } )
			.click();
		await expect( said ).toContainText( 'Runs no longer update it.' );
		expect( roleOf( adapted ) ).toBe( 'adaptation' );
	} );
} );
