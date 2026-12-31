/**
 * Translating with UnSpar on the block lab, through the fake UnSpar inside
 * the lab (tools/lab/fake-unspar.php: its consent page, its purchase page
 * and its in-process API, where batch n of a job is done
 * `(n + 1) * batch_seconds` after the submit, two seconds by default):
 *
 * - flow A (`ux.md` 7.2) from Translations (with its filter), the
 *   Overview, the block editor and Strings: "Connect UnSpar" in the
 *   Translate dialog, "Connect site" on the consent page, back on the same
 *   screen with the dialog reopened, UnSpar chosen and the estimate
 *   loading, then "Translate" and the first "Done: … · Open" line. The
 *   runs are not held: the dialog's reads of the run start Action
 *   Scheduler's queue runner (`Jobs\QueueKick`), as on a real site. The
 *   time from the click on "Translate" to the first page line is measured
 *   in the page and must stay under ten seconds; each measurement is
 *   written to `$SITECHORUS_LAB_DIR/browser/unspar-first-page.json`;
 * - a translator without the manage rights sees UnSpar greyed with "Ask
 *   someone who manages SiteChorus to connect UnSpar." and no button;
 * - flow B (`ux.md` 7.3 and 7.4): a team with free words only gets
 *   "Translate 2 posts for free" and "Buy 1 credit and translate all 4";
 *   the purchase in a second tab starts the whole run by itself, and the
 *   purchase tab says the translation continues in the other tab;
 * - every state of the dialog (not connected, connecting, estimate,
 *   Standard, estimating, not enough credits, waiting for a purchase,
 *   credits arrived, free start under review, free run, buying, running,
 *   first page, finished with its cost, failed item, one language left
 *   out, connection ended) and of the Job screen for an UnSpar run at 390,
 *   768 and 1440 px, in the default and the Midnight colour scheme, with
 *   axe and the one-primary check; at 1366×768 and 1440×900 every button
 *   of the dialog's footer lies inside the screen and the dialog,
 *   with screenshots `unspar-<state>-<who>-1366x768` and `…-1440x900`;
 * - an estimate that reuses the texts of an earlier run says so and the
 *   run costs nothing; while UnSpar's translation service is down, a run
 *   pauses instead of failing its items and says so in the dialog, on the
 *   Jobs list, on its own screen and under Needs attention, and finishes by
 *   itself afterwards; at the same widths, schemes and checks, with the
 *   keyboard;
 * - "Translate this part" with UnSpar and Standard runs and applies the
 *   part; a refused request (400) shows a plain sentence with the code;
 *   "Cancel" on the consent page comes back to the dialog with "You
 *   cancelled in UnSpar. Nothing was connected."; "Connect UnSpar" from
 *   the block editor saves an unsaved edit first, with no "Leave site?";
 *   a selection with a language UnSpar does not translate runs UnSpar for
 *   the others and names the one left out;
 * - with JavaScript off (`@no-js`): the dialog's page connects UnSpar,
 *   comes back with the estimate and starts the run; it names reused
 *   texts, and a paused run says why on Jobs, its screen and the Overview.
 *
 * The lab's UnSpar state is reset before each test; each test makes its
 * own posts, so it does not depend on what other tests translated.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const {
	WIDTHS,
	clearAttention,
	editorScenario,
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	expectOnePrimary,
	holdRuns,
	labWp,
	logIn,
	quietBlockEditor,
	screenshot,
	screenshotsWanted,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 600_000 } );

const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const DIALOG = '.components-modal__frame.sitechorus-translate';
const TRANSLATIONS = '/wp-admin/admin.php?page=sitechorus-translations';
const OVERVIEW = '/wp-admin/admin.php?page=sitechorus';
const JOBS = '/wp-admin/admin.php?page=sitechorus-jobs';
const STRINGS = '/wp-admin/admin.php?page=sitechorus-strings&edition=de';
// What an estimate says about the texts of an earlier run, and a run while UnSpar is down.
const REUSED =
	/\d+ parts use texts UnSpar sent on \d+ [A-Z][a-z]+( \d{4})? for an earlier run\. They cost nothing\./;
const PAUSED =
	/Paused: UnSpar cannot translate right now\. SiteChorus tries again at \d{1,2}:\d{2}( [ap]m)? and goes on by itself when UnSpar works again\. Nothing waiting was charged\./;
// The bar of `ux.md` 7.2: the first page appears within seconds.
const FIRST_PAGE_LIMIT_MS = 10_000;
const STRINGS_SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'strings-scenario.php'
);
const SEED_TAGLINE = 'Notizen aus einer erfundenen Küche und einem Garten';
const PARTS_SCENARIO = path.join(
	__dirname,
	'..',
	'..',
	'tools',
	'lab',
	'parts-scenario.php'
);
const MEASUREMENTS = path.join(
	process.env.SITECHORUS_LAB_DIR ||
		path.join( __dirname, '..', '..', '.lab' ),
	'browser',
	'unspar-first-page.json'
);

/**
 * Run PHP on the block lab with the fake UnSpar and the stored connection at hand.
 *
 * @param {string} php Code; `$fake` is the fake UnSpar, `$connection` the stored connection.
 * @return {string} What it printed.
 */
function onLab( php ) {
	return labWp( 'block', [
		'eval',
		`$fake = sitechorus_lab_fake_unspar(); $connection = new \\SiteChorus\\Sources\\UnSpar\\Connection(); ${ php }`,
	] );
}

/**
 * How the fake UnSpar's jobs run (`sitechorus_lab_fake_unspar_speed`);
 * empty for the lab's defaults (each batch two seconds).
 *
 * @param {Object|null} speed `batch_seconds`, `batches_per_poll`, `stall`, `outage`.
 */
function setSpeed( speed ) {
	labWp(
		'block',
		speed
			? [
					'option',
					'update',
					'sitechorus_lab_fake_unspar_speed',
					JSON.stringify( speed ),
				]
			: [ 'option', 'delete', 'sitechorus_lab_fake_unspar_speed' ]
	);
}

/**
 * Stops the runs still working, forgets the connection and starts the
 * fake UnSpar afresh with its default speed.
 */
function resetUnSpar() {
	labWp( 'block', [
		'eval',
		`$service = new \\SiteChorus\\Jobs\\JobService();
		foreach ( $service->list( \\SiteChorus\\Security\\Actor::system(), null, 100, null )['items'] as $job ) {
			if ( in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
				try {
					$service->cancel( \\SiteChorus\\Security\\Actor::system(), (string) $job['id'], false );
				} catch ( \\Throwable $error ) {
					unset( $error );
				}
			}
		}
		delete_option( "sitechorus_unspar" );
		delete_option( "sitechorus_lab_fake_unspar" );
		delete_option( "sitechorus_lab_fake_unspar_script" );
		delete_option( "sitechorus_lab_fake_unspar_speed" );`,
	] );
}

/**
 * English posts that are missing in every other language, published an
 * hour apart (the last one newest), each with this many words.
 *
 * @param {string[]} titles Titles.
 * @param {number}   words  Words of each post's text.
 * @return {number[]} Post IDs.
 */
function makePosts( titles, words = 24 ) {
	const vocabulary =
		'the quince tree by the shed gives fruit late in autumn when the leaves turn yellow and the first frost settles on the beds near the old stone wall'.split(
			' '
		);
	// Each post's own text: UnSpar counts repeats within a request and
	// texts it translated before as free.
	const contents = titles.map( ( title ) => {
		const paragraphs = [];
		for ( let done = 0; done < words; done += 200 ) {
			const count = Math.min( 200, words - done ) - 1;
			const text = Array.from(
				{ length: count },
				( _, index ) =>
					vocabulary[ ( done + index ) % vocabulary.length ]
			).join( ' ' );
			paragraphs.push(
				`<!-- wp:paragraph --><p>${ title.replace(
					/\s+/g,
					''
				) } ${ text }.</p><!-- /wp:paragraph -->`
			);
		}
		return paragraphs.join( '\n\n' );
	} );
	const payload = Buffer.from(
		JSON.stringify( { titles, contents } )
	).toString( 'base64' );
	return JSON.parse(
		labWp( 'block', [
			'eval',
			`$data = json_decode( base64_decode( '${ payload }' ), true );
			$ids  = array();
			$last = count( $data['titles'] );
			foreach ( $data['titles'] as $index => $title ) {
				$ids[] = \\SiteChorus\\Editions\\EditionContext::creating_in(
					'en',
					static fn () => wp_insert_post(
						array(
							'post_title'   => $title,
							'post_status'  => 'publish',
							'post_author'  => 1,
							'post_date'    => wp_date( 'Y-m-d H:i:s', time() - ( $last - $index ) * HOUR_IN_SECONDS ),
							'post_content' => $data['contents'][ $index ],
						),
						true
					)
				);
			}
			echo wp_json_encode( $ids );`,
		] )
	);
}

/**
 * Runs a check and reports its failure without stopping the test, so one
 * run shows every state's problems and the rest of the flow is still
 * checked.
 *
 * @param {Function} check An async check that throws when it fails.
 * @param {string}   what  What is checked, for the report.
 */
async function softly( check, what = 'check' ) {
	try {
		await check();
	} catch ( error ) {
		expect.soft( error.message, what ).toBe( '' );
	}
}

/**
 * The live Overview (French live and the checklist's answers given), or
 * back to the seeded first run, as admin-layouts.spec.js does it.
 *
 * @param {boolean} live Whether the Overview is the live one.
 */
function liveOverview( live ) {
	labWp( 'block', [
		'sitechorus',
		'editions',
		live ? 'launch' : 'hide',
		'fr',
	] );
	labWp( 'block', [
		'eval',
		`( new SiteChorus\\Settings\\SettingsService() )->update( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), array( "setup" => array( "translate_by_hand" => ${ live }, "switcher_placed" => ${ live } ) ) );`,
	] );
}

/**
 * Makes these posts the only ones missing in German, or takes that back:
 * everything else without a German version counts as left untranslated. The
 * Overview translates all that is missing, so its run would otherwise also
 * hold the pages, posts and terms other tests left, some of them first.
 *
 * @param {number[]|null} posts Post IDs, null to take it back.
 */
function onlyMissingInGerman( posts ) {
	onLab(
		posts
			? `$catalog = new \\SiteChorus\\Content\\ContentCatalog();
			$kept    = json_decode( '${ JSON.stringify( posts ) }' );
			$after   = null;
			do {
				$page  = $catalog->list( \\SiteChorus\\Security\\Actor::command_line(), array( 'edition' => 'de', 'status' => 'missing' ), 200, $after );
				$after = $page['next'];
				foreach ( $page['items'] as $item ) {
					if ( 'post' !== $item['kind'] || ! in_array( (int) $item['id'], $kept, true ) ) {
						add_metadata( $item['kind'], (int) $item['id'], \\SiteChorus\\Content\\LeftUntranslated::META, 'de' );
					}
				}
			} while ( null !== $after );`
			: `foreach ( array( 'post', 'term' ) as $kind ) {
				delete_metadata( $kind, 0, \\SiteChorus\\Content\\LeftUntranslated::META, 'de', true );
			}`
	);
}

/**
 * A word that names one test's posts, so its filter finds only them.
 *
 * @param {string} word The test's word.
 * @return {string} The word with a suffix of this run.
 */
function tagged( word ) {
	return `${ word }${ Date.now().toString( 36 ) }`;
}

/**
 * The Translate dialog.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The dialog.
 */
function dialog( page ) {
	return page.locator( DIALOG );
}

/**
 * UnSpar's card in the dialog.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The card.
 */
function unsparCard( page ) {
	return dialog( page ).locator( '[data-sitechorus-source="unspar"]' );
}

/**
 * The dialog's primary button.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The button.
 */
function primary( page ) {
	return dialog( page ).locator(
		'.sc-dialog-foot .components-button.is-primary'
	);
}

/**
 * Translations filtered to the posts missing in a language whose title
 * has the word.
 *
 * @param {string} edition Language ID.
 * @param {string} word    Search word.
 * @return {string} Address.
 */
function missingPosts( edition, word ) {
	return `${ TRANSLATIONS }&edition=${ edition }&status=missing&type=post%3Apost&search=${ word }`;
}

/**
 * Opens the dialog from Translations for every listed row.
 *
 * @param {import('@playwright/test').Page} page    Page.
 * @param {string}                          address The filtered list.
 * @param {number}                          rows    Rows the list must show.
 */
async function openFromTranslations( page, address, rows ) {
	await page.goto( site( 'block' ).at( address ) );
	const boxes = page.locator( 'input[name="rows[]"]' );
	await expect( boxes ).toHaveCount( rows );
	for ( let index = 0; index < rows; index++ ) {
		await boxes.nth( index ).check();
	}
	await page.locator( '#sitechorus-bulk' ).selectOption( 'translate' );
	await page
		.locator( '[data-sitechorus-bulk-bar]' )
		.getByRole( 'button', { name: 'Apply' } )
		.click();
	await expect( dialog( page ) ).toBeVisible();
}

/**
 * "Connect UnSpar" in the dialog, "Connect site" on UnSpar's consent page,
 * the callback's sentence, and back on the screen the dialog was opened
 * from with the dialog open again.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {RegExp}                          back Where the browser comes back to.
 */
async function connectFromDialog( page, back ) {
	const card = unsparCard( page );
	await expect( card ).toHaveClass( /sc-choice--off/ );
	await expect( card ).toContainText(
		'Paid service by UnSpar, free to start. A review pass with Standard.'
	);
	await card.getByRole( 'button', { name: 'Connect UnSpar' } ).click();
	await expect( page ).toHaveURL( /\/fake-unspar\/mcp\/oauth\/authorize\?/ );
	await expect(
		page.getByText( 'Translations are charged to your team Birkenhof.' )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Connect site' } ).click();
	await expect( page ).toHaveURL( /page=sitechorus-unspar-callback/ );
	await expect(
		page.getByText(
			'Connected to UnSpar (Birkenhof). 25 credits. Taking you back…'
		)
	).toBeVisible();
	await page.waitForURL( back, { timeout: 30_000 } );
	await expect( dialog( page ) ).toBeVisible( { timeout: 60_000 } );
}

/**
 * Expects the reopened dialog with UnSpar chosen and its estimate on screen.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {RegExp}                          label The primary button's label.
 */
async function expectUnSparEstimate( page, label ) {
	await expect(
		dialog( page ).locator( 'input[value="unspar"]' )
	).toBeChecked();
	await expect( unsparCard( page ) ).toContainText(
		/Connected to UnSpar \(Birkenhof\) · \d+ credits?/
	);
	await expect( primary( page ) ).toHaveText( label, { timeout: 30_000 } );
	await expect( primary( page ) ).toBeEnabled();
	await expect(
		dialog( page ).locator( '[data-sitechorus-estimate]' )
	).toContainText( 'Economy quality (one pass).' );
	await expect( dialog( page ).locator( '.sc-dialog-foot' ) ).toContainText(
		'Only the texts of these items go to UnSpar, with your glossary and translation notes, already for the estimate. Nothing is charged until you click Translate.'
	);
}

/**
 * Clicks the primary button and measures in the page the time until the
 * first "Done: …" line (with its "Open" link unless `link` is false).
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          from Where the dialog was opened.
 * @param {boolean}                         link Whether the line links the translation.
 * @return {Promise<number>} Milliseconds.
 */
async function translateAndMeasure( page, from, link = true ) {
	await page.evaluate(
		( [ selector, withLink ] ) => {
			window.sitechorusFirstPage = { clicked: null, shown: null };
			document.addEventListener(
				'click',
				( event ) => {
					if (
						window.sitechorusFirstPage.clicked === null &&
						event.target.closest(
							`${ selector } .sc-dialog-foot .components-button.is-primary`
						)
					) {
						window.sitechorusFirstPage.clicked = performance.now();
					}
				},
				true
			);
			const observer = new window.MutationObserver( () => {
				const done = Array.from(
					document.querySelectorAll(
						`${ selector } .sc-translate-lines li`
					)
				).some(
					( line ) =>
						/^Done: /.test( line.textContent ) &&
						( ! withLink || line.querySelector( 'a[href]' ) )
				);
				if ( done && window.sitechorusFirstPage.shown === null ) {
					window.sitechorusFirstPage.shown = performance.now();
					observer.disconnect();
				}
			} );
			observer.observe( document.body, {
				childList: true,
				subtree: true,
				characterData: true,
			} );
		},
		[ DIALOG, link ]
	);

	await primary( page ).click();
	await expect( dialog( page ) ).toContainText(
		/Translating .+ into .+\. \d+ of \d+ done\./
	);
	const first = dialog( page )
		.locator( '.sc-translate-lines li' )
		.filter( { hasText: /^Done: / } )
		.first();
	// Without the queue runner's start the first action waits for WP-Cron,
	// about a minute; the measurement below says so, the rest of the flow
	// is still checked.
	await expect( first ).toBeVisible( { timeout: 180_000 } );
	if ( link ) {
		await expect(
			first.getByRole( 'link', { name: /^Open / } )
		).toHaveAttribute( 'href', /post\.php\?(.*&)?post=\d+|term\.php/ );
	}
	const times = await page.evaluate( () => window.sitechorusFirstPage );
	const ms = Math.round( times.shown - times.clicked );
	record( from, ms );
	expect
		.soft( ms, `from "Translate" to the first page line, from ${ from }` )
		.toBeLessThan( FIRST_PAGE_LIMIT_MS );
	return ms;
}

/**
 * Keeps a measurement for the QA note and the test report.
 *
 * @param {string} from Where the dialog was opened.
 * @param {number} ms   Milliseconds.
 */
function record( from, ms ) {
	test.info().annotations.push( {
		type: 'first page',
		description: `${ from }: ${ ms } ms`,
	} );
	let list = [];
	try {
		list = JSON.parse( fs.readFileSync( MEASUREMENTS, 'utf8' ) );
	} catch {
		list = [];
	}
	list.push( { from, ms, at: new Date().toISOString() } );
	fs.mkdirSync( path.dirname( MEASUREMENTS ), { recursive: true } );
	fs.writeFileSync( MEASUREMENTS, JSON.stringify( list, null, '\t' ) );
	// eslint-disable-next-line no-console
	console.log( `First page from ${ from }: ${ ms } ms` );
}

/**
 * Waits until the dialog says the run ended with every item done, and
 * closes it.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {number}                          items Items of the run.
 */
async function expectAllDone( page, items ) {
	await expect(
		dialog( page ).locator( '[data-sitechorus-progress]' )
	).toContainText( `${ items } of ${ items } done.`, { timeout: 120_000 } );
	await expect(
		dialog( page ).locator( '.sc-translate-lines li' )
	).toHaveCount( items );
	await expect(
		dialog( page ).locator( '.sc-translate-failed' )
	).toHaveCount( 0 );
	await expect(
		dialog( page ).getByRole( 'link', { name: 'Open the run' } )
	).toBeVisible();
}

/**
 * Closes the finished dialog.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function closeDialog( page ) {
	await dialog( page )
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Close' } )
		.click();
	await expect( dialog( page ) ).toHaveCount( 0 );
	// Closing it after a finished run reloads the screen behind it, which
	// keeps the result in session storage until the reloaded page has
	// shown it (`reloadAfterRun()`). Wait for that, or on a busy machine
	// the reload can land after the next page the test opens.
	await expect
		.poll(
			() =>
				page
					.evaluate(
						() =>
							null ===
								window.sessionStorage.getItem(
									'sitechorus-after-run'
								) && 'complete' === document.readyState
					)
					.catch( () => false ),
			{ timeout: 20_000 }
		)
		.toBe( true );
}

/**
 * Closes the dialog before anything started, with its "Cancel".
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function cancelDialog( page ) {
	await dialog( page )
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Cancel' } )
		.click();
	await expect( dialog( page ) ).toHaveCount( 0 );
}

test.beforeAll( () => {
	holdRuns( 'block', false );
	quietBlockEditor( 'block' );
} );

test.beforeEach( () => {
	holdRuns( 'block', false );
	resetUnSpar();
} );

test.afterAll( () => {
	holdRuns( 'block', false );
	resetUnSpar();
} );

test( 'flow A from Translations: connect from the dialog, come back to the filtered list with the estimate loading, and the first page appears', async ( {
	page,
} ) => {
	const word = tagged( 'Quince' );
	makePosts( [ `${ word } jelly`, `${ word } paste` ] );
	await logIn( page, 'block' );
	const list = missingPosts( 'fr', word );
	await openFromTranslations( page, list, 2 );
	await expect( dialog( page ) ).toContainText( '2 posts into French.' );

	// The estimate answers late, so the dialog is seen loading it.
	let release;
	const held = new Promise( ( resolve ) => {
		release = resolve;
	} );
	let estimates = 0;
	await page.route(
		( url ) =>
			url.href.includes( 'jobs%2Festimate' ) ||
			url.pathname.endsWith( '/jobs/estimate' ),
		async ( route ) => {
			estimates++;
			await held;
			await route.continue();
		}
	);

	await connectFromDialog(
		page,
		new RegExp( `page=sitechorus-translations&.*search=${ word }` )
	);
	// The filter of the list is back, and the address lost `resume`.
	await expect( page ).toHaveURL( /edition=fr/ );
	await expect( page ).toHaveURL( /status=missing/ );
	await expect( page ).not.toHaveURL( /resume=/ );
	await expect( dialog( page ) ).toContainText( '2 posts into French.' );
	await expect(
		dialog( page ).locator( 'input[value="unspar"]' )
	).toBeChecked();
	await expect( primary( page ) ).toHaveText( 'Estimating…' );
	await expect( primary( page ) ).toBeDisabled();
	await expect(
		dialog( page ).locator( '.sc-translate-estimate' )
	).toHaveAttribute( 'aria-busy', 'true' );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );
	release();
	await page.unrouteAll( { behavior: 'wait' } );
	expect( estimates ).toBeGreaterThan( 0 );

	await expectUnSparEstimate( page, 'Translate 2 posts' );
	await expect(
		dialog( page ).locator( '[data-sitechorus-estimate]' )
	).toContainText( /of your 25\./ );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );

	await translateAndMeasure( page, 'Translations' );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );
	await expectAllDone( page, 2 );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );

	// The run's Job screen tells the story.
	const run = await dialog( page )
		.getByRole( 'link', { name: 'Open the run' } )
		.getAttribute( 'href' );
	await closeDialog( page );
	await page.goto( new URL( run, site( 'block' ).url ).href );
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done' );
	await expect( page.locator( '.wrap.sitechorus-admin' ) ).toContainText(
		'2 posts into French with UnSpar'
	);
	await expect( page.locator( '.sc-intro' ) ).toContainText(
		/2 items translated\. Estimated \d+ credits?, charged \d+/
	);
	await softly( () => expectAccessibleAdmin( page ), 'axe' );

	// The French translations are there.
	await page.goto( site( 'block' ).at( missingPosts( 'fr', word ) ) );
	await expect( page.locator( 'input[name="rows[]"]' ) ).toHaveCount( 0 );
} );

test( 'flow A from the Overview: the language row opens the dialog, and it reopens there after connecting', async ( {
	page,
} ) => {
	const word = tagged( 'Medlar' );
	onlyMissingInGerman(
		makePosts( [ `${ word } one`, `${ word } two`, `${ word } three` ] )
	);
	liveOverview( true );
	try {
		await overviewFlow( page );
	} finally {
		liveOverview( false );
		onlyMissingInGerman( null );
	}
} );

/**
 * Flow A from the live Overview's coverage table.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function overviewFlow( page ) {
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus' )
	);
	const row = page.getByRole( 'link', {
		name: /^Translate \d+ missing German$/,
	} );
	const missing = Number(
		( ( await row.innerText() ).match( /Translate (\d+) missing/ ) ||
			[] )[ 1 ]
	);
	expect( missing ).toBeGreaterThan( 0 );
	await row.click();
	await expect( dialog( page ) ).toBeVisible();
	await expect( dialog( page ) ).toContainText( 'into German' );

	await connectFromDialog( page, /page=sitechorus(&|$)/ );
	await expect( page ).not.toHaveURL( /page=sitechorus-/ );
	await expect( dialog( page ) ).toContainText( 'into German' );
	await expectUnSparEstimate(
		page,
		// Everything missing in German holds pages, posts and terms.
		new RegExp( `^Translate ${ missing } (items?|posts?|pages?)$` )
	);
	await softly( () => expectAccessibleAdmin( page ), 'axe' );

	await translateAndMeasure( page, 'Overview' );
	// The rest follow, faster.
	setSpeed( { batch_seconds: 0 } );
	await expectAllDone( page, missing );
	await closeDialog( page );

	// The Overview's Translate card names UnSpar once it is connected.
	await page.reload();
	await expect( page.locator( '.wrap.sitechorus-admin' ) ).toContainText(
		/You can translate it with UnSpar\.|With UnSpar, about \d+ credits?\./
	);

	// Activity tells the story: the connection (naming the person once)
	// and the run with UnSpar.
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-activity&kind=settings'
		)
	);
	await expect
		.soft( page.locator( '.wrap.sitechorus-admin' ) )
		.toContainText( 'Lena Hartmann connected UnSpar (Birkenhof).' );
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-activity&kind=runs'
		)
	);
	await expect( page.locator( '.wrap.sitechorus-admin' ) ).toContainText(
		/UnSpar translated .+ into German\. [\d,]+ words, \d+ credits?( \(free start\))?\./
	);
}

test( 'flow A from the block editor: the panel opens the dialog, and the editor reopens it with sitechorus_resume', async ( {
	page,
} ) => {
	const title = tagged( 'Sloe' );
	const post = editorScenario( 'block', 'post', 'en', title );
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at( `/wp-admin/post.php?post=${ post }&action=edit` )
	);
	const panel = page.locator(
		'.components-panel__body.sitechorus-editor-panel'
	);
	const row = panel.locator(
		'.sitechorus-editor-panel__row[data-edition="de"]'
	);
	await expect( row ).toBeVisible( { timeout: 60_000 } );
	await row.getByRole( 'button', { name: 'Translate… into German' } ).click();
	await expect( dialog( page ) ).toBeVisible();
	await expect( dialog( page ) ).toContainText( 'into German' );

	await connectFromDialog(
		page,
		new RegExp( `post\\.php\\?post=${ post }&action=edit` )
	);
	await expect( dialog( page ) ).toContainText( 'into German' );
	await expectUnSparEstimate( page, 'Translate 1 post' );
	await expect( page ).not.toHaveURL( /sitechorus_resume=/ );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );

	await translateAndMeasure( page, 'the block editor' );
	await expectAllDone( page, 1 );
	await closeDialog( page );
	await expect( row.locator( '.sc-chip' ) ).toHaveText( 'Up to date', {
		timeout: 30_000,
	} );
} );

test( 'flow A from Strings: the checked text opens the dialog, and Strings reopens it after connecting', async ( {
	page,
} ) => {
	const scenario = ( ...args ) =>
		labWp( 'block', [ 'eval-file', STRINGS_SCENARIO, ...args ] ).trim();
	scenario( 'reset' );
	scenario( 'scan' );
	try {
		await logIn( page, 'block' );
		await page.goto(
			site( 'block' ).at( `${ STRINGS }&search=Subscribe` )
		);
		const subscribe = page
			.locator( 'tr[data-sitechorus-string-row]' )
			.filter( {
				has: page.locator( '.sc-string-text > .sc-strong', {
					hasText: /^Subscribe$/,
				} ),
			} )
			.first();
		await subscribe.locator( 'input[type="checkbox"]' ).check();
		await page
			.getByRole( 'button', { name: 'Translate checked with…' } )
			.click();
		await expect( dialog( page ) ).toContainText(
			'1 theme or plugin text into German.'
		);

		await connectFromDialog( page, /page=sitechorus-strings/ );
		await expect( dialog( page ) ).toContainText(
			'1 theme or plugin text into German.'
		);
		await expectUnSparEstimate( page, 'Translate 1 item' );
		await softly( () => expectAccessibleAdmin( page ), 'axe' );

		// A theme text has no page to open: the line says it is done.
		await translateAndMeasure( page, 'Strings', false );
		await expectAllDone( page, 1 );
		await closeDialog( page );
		await page.goto(
			site( 'block' ).at( `${ STRINGS }&search=Subscribe` )
		);
		await expect(
			page
				.locator( 'tr[data-sitechorus-string-row]' )
				.filter( {
					has: page.locator( '.sc-string-text > .sc-strong', {
						hasText: /^Subscribe$/,
					} ),
				} )
				.first()
				.locator( '.sc-chip' )
		).toHaveText( 'Translated · by a run' );
	} finally {
		scenario( 'reset' );
		labWp( 'block', [
			'sitechorus',
			'site-texts',
			'set',
			'--edition=de',
			`blogdescription=${ SEED_TAGLINE }`,
		] );
	}
} );

test( 'a translator who may not manage SiteChorus sees UnSpar greyed with "Ask someone…" and no button', async ( {
	page,
} ) => {
	const word = tagged( 'Rowan' );
	makePosts( [ `${ word } berries` ] );
	// In the Fresh scheme, whose blue needs white button text: the light grey
	// of WordPress 7.1's design tokens is too faint on it.
	labWp( 'block', [
		'user',
		'meta',
		'update',
		site( 'block' ).seed.translator.login,
		'admin_color',
		'fresh',
	] );
	await logIn( page, 'block', 'translator' );
	await openFromTranslations( page, missingPosts( 'fr', word ), 1 );
	const card = unsparCard( page );
	await expect( card ).toHaveClass( /sc-choice--off/ );
	await expect( card ).toContainText(
		'Ask someone who manages SiteChorus to connect UnSpar.'
	);
	await expect( card.getByRole( 'button' ) ).toHaveCount( 0 );
	await expect( card.locator( 'input[type="radio"]' ) ).toBeDisabled();

	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		await softly( () => expectAccessibleAdmin( page ), 'axe' );
		await expectNoOverflow( page, `ask-someone at ${ width } px` );
		if ( screenshotsWanted() ) {
			await screenshot( page, `unspar-dialog-ask-someone-${ width }` );
		}
	}
} );

test( 'flow B: free words only, the free run on offer, and a purchase in a second tab starts the whole run by itself', async ( {
	page,
	context,
} ) => {
	const word = tagged( 'Orchard' );
	// Four pages of about 1,200 words; 3,000 free words cover the two newest.
	makePosts(
		[ 1, 2, 3, 4 ].map( ( number ) => `${ word } diary ${ number }` ),
		1200
	);
	onLab( '$fake->set_balance( 0, 3000 );' );
	await logIn( page, 'block' );
	await connectOnTheCard( page );

	await openFromTranslations( page, missingPosts( 'fr', word ), 4 );
	await expect( dialog( page ) ).toContainText( '4 posts into French.' );
	await expect( unsparCard( page ) ).toContainText(
		'Connected to UnSpar (Birkenhof) · 0 credits · 3,000 free words left'
	);
	await expect( primary( page ) ).toHaveText( 'Translate 2 posts for free', {
		timeout: 30_000,
	} );
	await expect( primary( page ) ).toBeEnabled();
	const buy = dialog( page ).getByRole( 'button', {
		name: 'Buy 1 credit and translate all 4',
	} );
	await expect( buy ).toBeVisible();
	await expect(
		dialog( page ).locator( '[data-sitechorus-estimate]' )
	).toContainText( /Your free start covers 3,000 words/ );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );

	// "Buy 1 credit and translate all 4" opens UnSpar's purchase page in a new tab.
	const [ purchase ] = await Promise.all( [
		context.waitForEvent( 'page' ),
		buy.click(),
	] );
	await purchase.waitForLoadState();
	await expect( purchase ).toHaveURL( /\/fake-unspar\/credits\/purchase\?/ );
	await expect( purchase ).toHaveURL( /return_to=/ );
	await expect(
		purchase.getByText(
			'Your team Birkenhof needs 1 more credit for this translation.'
		)
	).toBeVisible();

	// The dialog waits for the purchase and says so.
	await expect(
		dialog( page ).locator( '[data-sitechorus-problem]' )
	).toContainText(
		'Waiting for your purchase in the other tab. This updates by itself.'
	);
	await softly( () => expectAccessibleAdmin( page ), 'axe' );

	await purchase.getByRole( 'button', { name: 'Buy 25 credits' } ).click();
	await expect(
		purchase.getByText( 'Done. 25 credits are on your team Birkenhof.' )
	).toBeVisible();
	// The purchase tab comes back to the callback by itself.
	await purchase.waitForURL( /page=sitechorus-unspar-callback.*purchase=1/, {
		timeout: 15_000,
	} );
	// The dialog in the other tab may start the run with the new credits
	// before this page reads the balance, which then shows the 24 left once
	// the run took the 1 credit it needs.
	await expect( purchase.locator( '.sc-unspar-callback' ) ).toContainText(
		/Birkenhof has 2[45] UnSpar credits\. Your translation continues in the other tab\./
	);
	await expect(
		purchase
			.locator( '.sc-unspar-callback' )
			.getByRole( 'link', { name: 'Jobs' } )
	).toBeVisible();
	await expect(
		purchase
			.locator( '.sc-unspar-callback' )
			.getByRole( 'link', { name: 'Translations' } )
	).toBeVisible();
	await expect( purchase.locator( 'h1' ) ).toContainText( 'Buy credits' );
	await softly( () => expectAccessibleAdmin( purchase ), 'axe' );
	await purchase.close();

	// The person confirmed the whole run with the purchase: once the
	// credits are there, it starts by itself, as the purchase tab said.
	await page.bringToFront();
	await expect(
		dialog( page ).locator( '[data-sitechorus-progress]' )
	).toContainText( /Translating 4 posts into French\./, {
		timeout: 30_000,
	} );
	await expect( buy ).toHaveCount( 0 );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );
	await expectAllDone( page, 4 );
	await expect(
		dialog( page ).locator( '[data-sitechorus-cost]' )
	).toHaveText( /^[\d,]+ words, \d+ credits?\.$/ );
	expect(
		JSON.parse( onLab( 'echo wp_json_encode( $fake->team() );' ) ).credits
	).toBeLessThan( 25 );
	await closeDialog( page );
} );

test( 'flow B: the free run starts at once and translates the newest pages', async ( {
	page,
} ) => {
	const word = tagged( 'Bramble' );
	makePosts(
		[ 1, 2, 3, 4 ].map( ( number ) => `${ word } notes ${ number }` ),
		1200
	);
	onLab( '$fake->set_balance( 0, 3000 );' );
	await logIn( page, 'block' );
	await connectOnTheCard( page );

	await openFromTranslations( page, missingPosts( 'fr', word ), 4 );
	await expect( primary( page ) ).toHaveText( 'Translate 2 posts for free', {
		timeout: 30_000,
	} );
	await translateAndMeasure( page, 'flow B, the free run' );
	await expectAllDone( page, 2 );
	const lines = await dialog( page )
		.locator( '.sc-translate-lines li' )
		.allInnerTexts();
	expect( lines.join( '\n' ) ).toContain( `${ word } notes 4` );
	expect( lines.join( '\n' ) ).toContain( `${ word } notes 3` );
	await closeDialog( page );

	// The two older pages are still missing; nothing was charged.
	await page.goto( site( 'block' ).at( missingPosts( 'fr', word ) ) );
	await expect( page.locator( 'input[name="rows[]"]' ) ).toHaveCount( 2 );
	expect(
		JSON.parse( onLab( 'echo wp_json_encode( $fake->team() );' ) ).credits
	).toBe( 0 );
} );

/**
 * Connects UnSpar on its source card (Settings → Translation sources).
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function connectOnTheCard( page ) {
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-settings&tab=sources'
		)
	);
	await page
		.locator( 'section.sc-unspar' )
		.getByRole( 'button', { name: 'Connect UnSpar' } )
		.click();
	await page.getByRole( 'button', { name: 'Connect site' } ).click();
	await expect( page ).toHaveURL( /tab=sources&notice=unspar_connected/, {
		timeout: 15_000,
	} );
}

/**
 * Expects no horizontal scrolling.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          what The state, for the message.
 */
async function expectNoOverflow( page, what ) {
	const overflow = await page.evaluate(
		() =>
			document.documentElement.scrollWidth >
			document.documentElement.clientWidth
	);
	expect.soft( overflow, what ).toBe( false );
}

/**
 * Axe on the open dialog (or the screen's wrap) in the Midnight scheme.
 * WordPress's own buttons there (the theme colour #e14d43) fall short of
 * 4.5:1 on every admin screen; that palette is WordPress's, so buttons are
 * left out and everything else is checked.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectAccessibleInMidnight( page ) {
	const scope = ( await page.locator( DIALOG ).count() )
		? DIALOG
		: '.wrap.sitechorus-admin';
	if ( scope === DIALOG ) {
		await page
			.locator( DIALOG )
			.evaluate( ( frame ) =>
				Promise.all(
					frame
						.getAnimations()
						.map( ( animation ) => animation.finished )
				)
			);
	}
	const results = await new AxeBuilder( { page } )
		.include( scope )
		.exclude( `${ scope } .button` )
		.exclude( `${ scope } .components-button` )
		.withTags( WCAG )
		.analyze();
	expect(
		results.violations.map(
			( violation ) =>
				`${ violation.id }: ${ violation.nodes
					.map( ( node ) => node.target.join( ' ' ) )
					.join( ', ' ) }`
		),
		`axe on ${ scope } in Midnight`
	).toEqual( [] );
	await expectOnePrimary( page );
}

/**
 * Checks the current state at 390, 768 and 1440 px: axe, one primary
 * button, no horizontal scrolling, and a screenshot when wanted.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          name State.
 * @param {string}                          who  `default` or `dark`.
 */
async function everyWidth( page, name, who ) {
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		if ( who === 'dark' ) {
			await expectAccessibleInMidnight( page );
		} else {
			await softly( () => expectAccessibleAdmin( page ), 'axe' );
		}
		await expectNoOverflow( page, `${ name } (${ who }) at ${ width } px` );
		if ( screenshotsWanted() ) {
			await screenshot( page, `unspar-${ name }-${ who }-${ width }` );
		}
	}
	await expectButtonsOnLaptops( page, `${ name } (${ who })` );
	await page.setViewportSize( { width: 1440, height: 900 } );
}

// Common laptop screens: the dialog's buttons must never fall below the frame.
const LAPTOPS = [
	{ width: 1366, height: 768 },
	{ width: 1440, height: 900 },
];

/**
 * At 1366×768 and 1440×900 every button of the Translate dialog's footer
 * (the primary one included) lies inside the viewport and inside the
 * dialog's frame, and the frame is no taller than the screen; with a
 * screenshot of each when wanted. Other pages (the Job screen) are left
 * alone.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          what The state, for the message.
 */
async function expectButtonsOnLaptops( page, what ) {
	if ( ! ( await page.locator( DIALOG ).count() ) ) {
		return;
	}
	for ( const size of LAPTOPS ) {
		await page.setViewportSize( size );
		const boxes = await page.evaluate( ( selector ) => {
			const frame = document.querySelector( selector );
			const box = ( element ) => {
				const rect = element.getBoundingClientRect();
				return {
					top: rect.top,
					bottom: rect.bottom,
					left: rect.left,
					right: rect.right,
				};
			};
			return {
				frame: box( frame ),
				buttons: Array.from(
					frame.querySelectorAll(
						'.sc-dialog-foot button, .sc-dialog-foot a'
					)
				)
					.filter( ( button ) => button.offsetParent !== null )
					.map( ( button ) => ( {
						label: button.textContent.trim(),
						primary: button.classList.contains( 'is-primary' ),
						...box( button ),
					} ) ),
			};
		}, DIALOG );
		const where = `${ what } at ${ size.width }×${ size.height }`;
		expect
			.soft( boxes.buttons.length, `${ where }: the footer has buttons` )
			.toBeGreaterThan( 0 );
		expect
			.soft( boxes.frame.bottom, `${ where }: the frame fits the screen` )
			.toBeLessThanOrEqual( size.height );
		for ( const button of boxes.buttons ) {
			const name = `${ where }: "${ button.label }"${
				button.primary ? ' (primary)' : ''
			}`;
			expect
				.soft( button.top, `${ name } starts inside the screen` )
				.toBeGreaterThanOrEqual( 0 );
			expect
				.soft( button.bottom, `${ name } ends inside the screen` )
				.toBeLessThanOrEqual( size.height );
			expect
				.soft( button.bottom, `${ name } ends inside the dialog` )
				.toBeLessThanOrEqual( boxes.frame.bottom + 1 );
		}
		if ( screenshotsWanted() ) {
			await screenshot(
				page,
				`unspar-${ what.replace( /^(.*) \((.*)\)$/, '$1-$2' ) }-${
					size.width
				}x${ size.height }`
			);
		}
	}
}

/**
 * Asks for a new estimate by changing the quality and back.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function estimateAgain( page ) {
	const line = dialog( page ).locator( '[data-sitechorus-estimate]' );
	await dialog( page )
		.getByRole( 'button', { name: 'Change quality' } )
		.click();
	await expect( line ).toContainText(
		'Standard quality (with a review pass).',
		{
			timeout: 30_000,
		}
	);
	await dialog( page )
		.getByRole( 'button', { name: 'Change quality' } )
		.click();
	await expect( line ).toContainText( 'Economy quality (one pass).', {
		timeout: 30_000,
	} );
}

/**
 * Works the lab's queue with WP-CLI until the run's items match.
 *
 * @param {string}   job  Run ID.
 * @param {Function} done Gets the run's items; true when it may stop.
 */
async function workUntil( job, done ) {
	for ( let round = 0; round < 40; round++ ) {
		try {
			labWp( 'block', [ 'action-scheduler', 'run', '--quiet' ] );
		} catch ( error ) {
			// The loopback queue runner works on the run already; the next round reads where it got.
			if (
				! /too many concurrent batches/.test( String( error.message ) )
			) {
				throw error;
			}
		}
		const run = JSON.parse(
			labWp( 'block', [ 'sitechorus', 'jobs', 'show', job ] )
		);
		if ( done( run.items || [] ) ) {
			return;
		}
		await new Promise( ( resolve ) => setTimeout( resolve, 700 ) );
	}
	throw new Error( `The run ${ job } did not get there.` );
}

/**
 * Starts a run with UnSpar into French in a terminal, held until its
 * actions are worked.
 *
 * @param {number[]} posts Posts.
 * @return {string} Run ID.
 */
function startInTerminal( posts ) {
	return JSON.parse(
		labWp( 'block', [
			'sitechorus',
			'translate',
			...posts.map( String ),
			'--edition=fr',
			'--source=unspar',
			'--yes',
		] )
	).job.id;
}

/**
 * Leaves every text of a post with a failed run: someone writes the French
 * version while UnSpar works, so the run does not touch it, and deletes it
 * afterwards. The texts arrived three days ago.
 *
 * @param {number} post Post.
 */
function leaveReceivedTexts( post ) {
	holdRuns( 'block', true );
	setSpeed( { batch_seconds: 0 } );
	const run = startInTerminal( [ post ] );
	const left = onLab(
		`$jobs  = new \\SiteChorus\\Storage\\JobsTable();
		$items = new \\SiteChorus\\Storage\\JobItemsTable();
		$work  = static function ( ?float $budget ): void {
			( new \\SiteChorus\\Jobs\\Runner( null, null, null, null, null, $budget ) )->run( '${ run }' );
		};
		// The first action only sends the request.
		$work( 0.0 );
		$hand = \\SiteChorus\\Editions\\EditionContext::creating_in( 'fr', static fn () => wp_insert_post( array( 'post_title' => 'À la main', 'post_status' => 'draft' ) ) );
		( new \\SiteChorus\\Content\\TranslationGroups() )->link( \\SiteChorus\\Security\\Actor::system(), 'post', array( array( 'id' => ${ post } ), array( 'id' => $hand ) ) );
		for ( $round = 0; $round < 20 && 'failed' !== $jobs->find( '${ run }' )->status; $round++ ) {
			$work( null );
			sleep( 1 );
		}
		wp_delete_post( $hand, true );
		$item = $items->for_job( '${ run }' )[0];
		$then = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		$items->update( $item->id, array( 'received' => array_map( static fn ( array $text ): array => array( 'received_at' => $then ) + $text, $item->received ) ) );
		echo $item->status . ' ' . count( $item->received );`
	);
	expect( left.trim() ).toMatch( /^failed [1-9]\d*$/ );
	setSpeed( null );
	holdRuns( 'block', false );
}

/**
 * Works the lab's queue with WP-CLI until the run is paused.
 *
 * @param {string} job Run ID.
 */
async function workUntilPaused( job ) {
	for ( let round = 0; round < 20; round++ ) {
		labWp( 'block', [ 'action-scheduler', 'run', '--quiet', '--force' ] );
		const run = JSON.parse(
			labWp( 'block', [ 'sitechorus', 'jobs', 'show', job ] )
		);
		if ( run.paused ) {
			return;
		}
		await new Promise( ( resolve ) => setTimeout( resolve, 700 ) );
	}
	throw new Error( `The run ${ job } did not pause.` );
}

/**
 * UnSpar works again and the time of the paused run's next try has come.
 *
 * @param {string} job Run ID.
 */
function endOutage( job ) {
	setSpeed( { batch_seconds: 0 } );
	onLab(
		`$jobs  = new \\SiteChorus\\Storage\\JobsTable();
		$pause = $jobs->find( '${ job }' )->paused;
		$jobs->update( '${ job }', array( 'paused' => new \\SiteChorus\\Jobs\\RunPause( $pause->since, gmdate( 'Y-m-d H:i:s' ), $pause->reason, $pause->source, $pause->tries ) ) );
		as_unschedule_all_actions( \\SiteChorus\\Jobs\\Runner::HOOK, array( '${ job }' ), 'sitechorus' );
		\\SiteChorus\\Jobs\\Runner::schedule( '${ job }' );`
	);
}

for ( const who of [ 'default', 'dark' ] ) {
	test( `an estimate with reused texts and a run that pauses while UnSpar is down, at three widths with axe (${ who })`, async ( {
		page,
		context,
	} ) => {
		const again = tagged( who === 'dark' ? 'Medlar' : 'Damson' );
		const [ post ] = makePosts( [ `${ again } jam` ] );
		const word = tagged( who === 'dark' ? 'Sloe' : 'Bullace' );
		makePosts( [ `${ word } one`, `${ word } two`, `${ word } three` ] );
		await logIn( page, 'block', who );
		await connectOnTheCard( page );

		// The estimate says which texts it reuses and that they cost nothing.
		leaveReceivedTexts( post );
		await openFromTranslations( page, missingPosts( 'fr', again ), 1 );
		await dialog( page ).locator( 'input[value="unspar"]' ).check();
		await expectUnSparEstimate( page, 'Translate 1 post' );
		const line = dialog( page ).locator( '[data-sitechorus-estimate]' );
		await expect( line ).toContainText( REUSED );
		await expect( line ).toContainText( '0 credits' );
		await everyWidth( page, 'dialog-reused-texts', who );

		// With the keyboard: the run applies them without asking UnSpar.
		const sent = onLab( 'echo count( $fake->jobs() );' );
		await tabTo( page, primary( page ) );
		await page.keyboard.press( 'Enter' );
		await expectAllDone( page, 1 );
		expect( onLab( 'echo count( $fake->jobs() );' ) ).toBe( sent );
		await closeDialog( page );

		// UnSpar's translation service goes down: the run pauses and fails nothing.
		holdRuns( 'block', true );
		setSpeed( { batch_seconds: 0, outage: true } );
		await openFromTranslations( page, missingPosts( 'fr', word ), 3 );
		await expectUnSparEstimate( page, 'Translate 3 posts' );
		const [ started ] = await Promise.all( [
			page.waitForResponse(
				( response ) =>
					response.request().method() === 'POST' &&
					/jobs(\?|$)|jobs&|%2Fjobs$/.test( response.url() ) &&
					! /estimate/.test( response.url() ),
				{ timeout: 30_000 }
			),
			primary( page ).click(),
		] );
		const job = ( await started.json() ).job.id;
		await workUntilPaused( job );
		await expect(
			dialog( page ).locator( '[data-sitechorus-paused]' )
		).toHaveText( PAUSED, { timeout: 20_000 } );
		await expect( dialog( page ) ).toContainText( '0 of 3 done.' );
		await expect(
			dialog( page ).locator( '.sc-translate-failed' )
		).toHaveCount( 0 );
		await everyWidth( page, 'dialog-paused', who );

		// Under Needs attention, whose link opens the run with the keyboard.
		const screen = await context.newPage();
		clearAttention( 'block' );
		liveOverview( true );
		try {
			await screen.goto( site( 'block' ).at( OVERVIEW ) );
			const row = screen
				.locator( 'li, .sc-attention > *' )
				.filter( { hasText: 'A run into French is paused' } )
				.last();
			await expect( row ).toContainText(
				'A run into French is paused: UnSpar cannot translate right now. It goes on by itself when UnSpar works again.'
			);
			await expect(
				screen.locator( '[data-sitechorus-refresh="running-now"]' )
			).toContainText( PAUSED );
			await everyWidth( screen, 'overview-run-paused', who );
			await tabTo(
				screen,
				row.getByRole( 'link', { name: 'Open the run' } ),
				200
			);
			await screen.keyboard.press( 'Enter' );
			await expect( screen ).toHaveURL( new RegExp( `job=${ job }` ) );
		} finally {
			liveOverview( false );
		}

		// On its own screen and in the list the run stays "Running".
		const wrap = screen.locator( '.wrap.sitechorus-admin' );
		const chip = screen.locator( '.sc-head .sc-chip' );
		await expect( chip ).toHaveText( 'Running' );
		await expect( screen.locator( '.sc-intro' ) ).toContainText( PAUSED );
		await everyWidth( screen, 'job-paused', who );
		const jobScreen = screen.url();
		await screen.goto( site( 'block' ).at( JOBS ) );
		const listed = screen.locator( 'tbody tr' ).first();
		await expect( listed.locator( '.sc-paused' ) ).toHaveText( PAUSED );
		await expect( listed.locator( '.sc-chip' ) ).toHaveText( 'Running' );
		await everyWidth( screen, 'jobs-paused', who );
		await screen.goto( jobScreen );

		// UnSpar works again: the run finishes, and both pages follow by themselves.
		endOutage( job );
		holdRuns( 'block', false );
		await workUntil(
			job,
			( items ) =>
				items.length > 0 &&
				items.every( ( item ) => item.status === 'done' )
		);
		await expect( chip ).toHaveText( 'Done', { timeout: 20_000 } );
		await expect( wrap ).not.toContainText( 'Paused' );
		await expectAllDone( page, 3 );
		await expect(
			dialog( page ).locator( '[data-sitechorus-paused]' )
		).toHaveCount( 0 );
		await closeDialog( page );
		await screen.close();
	} );

	test( `every state of the dialog and the Job screen for an UnSpar run at three widths with axe (${ who })`, async ( {
		page,
		context,
	} ) => {
		const word = tagged( who === 'dark' ? 'Elder' : 'Hazel' );
		makePosts( [ `${ word } one`, `${ word } two` ] );
		const failing = tagged( who === 'dark' ? 'Walnut' : 'Cobnut' );
		makePosts( [ `${ failing } one`, `${ failing } two` ] );
		const spare = tagged( who === 'dark' ? 'Pecan' : 'Almond' );
		makePosts( [ `${ spare } one` ] );
		await logIn( page, 'block', who );
		const list = missingPosts( 'fr', word );

		// Not connected: greyed, with "Connect UnSpar".
		await openFromTranslations( page, list, 2 );
		await expect(
			unsparCard( page ).getByRole( 'button', { name: 'Connect UnSpar' } )
		).toBeVisible();
		await everyWidth( page, 'dialog-not-connected', who );

		// Connecting: the answer waits until the widths are checked.
		let connected;
		const connecting = new Promise( ( resolve ) => {
			connected = resolve;
		} );
		await page.route(
			( url ) =>
				url.href.includes( 'unspar%2Fconnect' ) ||
				url.pathname.endsWith( '/sources/unspar/connect' ),
			async ( route ) => {
				await connecting;
				await route.continue();
			}
		);
		await unsparCard( page )
			.getByRole( 'button', { name: 'Connect UnSpar' } )
			.click();
		await expect(
			unsparCard( page ).getByRole( 'button', { name: 'Connect UnSpar' } )
		).toBeDisabled();
		await everyWidth( page, 'dialog-connecting', who );
		connected();
		await page.unrouteAll( { behavior: 'wait' } );
		await expect( page ).toHaveURL(
			/\/fake-unspar\/mcp\/oauth\/authorize\?/
		);
		await page.getByRole( 'button', { name: 'Connect site' } ).click();
		await page.waitForURL( /page=sitechorus-translations/, {
			timeout: 30_000,
		} );
		await expect( dialog( page ) ).toBeVisible( { timeout: 60_000 } );

		// Connected: the estimate with credits.
		await expectUnSparEstimate( page, 'Translate 2 posts' );
		await everyWidth( page, 'dialog-estimate', who );

		// Standard quality.
		await dialog( page )
			.getByRole( 'button', { name: 'Change quality' } )
			.click();
		await expect(
			dialog( page ).locator( '[data-sitechorus-estimate]' )
		).toContainText( 'Standard quality (with a review pass).', {
			timeout: 30_000,
		} );
		// Free words are left, but not for Standard: the estimate says why it costs credits.
		await expect(
			dialog( page ).locator( '[data-sitechorus-estimate]' )
		).toContainText(
			/Standard is not part of the free start, so this run needs \d+ credits?\./
		);
		await everyWidth( page, 'dialog-standard', who );

		// Estimating: the answer waits until the widths are checked.
		let release;
		const held = new Promise( ( resolve ) => {
			release = resolve;
		} );
		await page.route(
			( url ) =>
				url.href.includes( 'jobs%2Festimate' ) ||
				url.pathname.endsWith( '/jobs/estimate' ),
			async ( route ) => {
				await held;
				await route.continue();
			}
		);
		await dialog( page )
			.getByRole( 'button', { name: 'Change quality' } )
			.click();
		await expect( primary( page ) ).toHaveText( 'Estimating…' );
		await everyWidth( page, 'dialog-estimating', who );
		release();
		await page.unrouteAll( { behavior: 'wait' } );
		await expect(
			dialog( page ).locator( '[data-sitechorus-estimate]' )
		).toContainText( 'Economy quality (one pass).', { timeout: 30_000 } );

		// No credits and no free words: the estimate says "You have none.",
		// and the callout keeps only "Buy credits".
		onLab( '$fake->set_balance( 0, 0 );' );
		await estimateAgain( page );
		await expect(
			dialog( page ).locator( '[data-sitechorus-estimate]' )
		).toContainText( /This run needs 1 credit\. You have none\./ );
		const callout = dialog( page ).locator( '[data-sitechorus-problem]' );
		await expect( callout ).not.toContainText( 'You need' );
		await expect(
			callout.getByRole( 'button', { name: 'Buy credits' } )
		).toBeVisible();
		await expect( primary( page ) ).toBeDisabled();
		await everyWidth( page, 'dialog-no-credits', who );

		// "Buy credits" in the callout: waiting for the purchase in the other
		// tab, which closes unused. It confirms no run, so the credits only
		// turn the callout green.
		const [ bought ] = await Promise.all( [
			context.waitForEvent( 'page' ),
			callout.getByRole( 'button', { name: 'Buy credits' } ).click(),
		] );
		await bought.close();
		await page.bringToFront();
		await expect( callout ).toContainText(
			'Waiting for your purchase in the other tab. This updates by itself.'
		);
		await expect(
			callout.getByRole( 'button', { name: 'Check again' } )
		).toBeVisible();
		await everyWidth( page, 'dialog-waiting', who );

		// The credits arrive: green, and the whole run for the person to start.
		onLab( '$fake->add_credits( 25 );' );
		await expect( callout ).toContainText( '25 credits are on your team.', {
			timeout: 20_000,
		} );
		await expect( primary( page ) ).toHaveText( 'Translate 2 posts', {
			timeout: 20_000,
		} );
		await everyWidth( page, 'dialog-credits-arrived', who );
		await cancelDialog( page );

		// The free start held by UnSpar's sign-up check: named, never "free to start".
		onLab(
			'$fake->set_balance( 0 ); $fake->set_allowance_state( "under_review" ); ( new \\SiteChorus\\Sources\\UnSpar\\UnSparService() )->try_check();'
		);
		await openFromTranslations( page, list, 2 );
		await dialog( page ).locator( 'input[value="unspar"]' ).check();
		await expect( unsparCard( page ) ).toContainText(
			'Your free start is being checked.',
			{ timeout: 30_000 }
		);
		await expect( unsparCard( page ) ).not.toContainText( 'free to start' );
		// The estimate says what the run needs; the callout keeps only "Buy credits".
		await expect(
			dialog( page ).locator( '[data-sitechorus-estimate]' )
		).toContainText( /This run needs \d+ credits?\. You have none\./, {
			timeout: 30_000,
		} );
		await expect(
			callout.getByRole( 'button', { name: 'Buy credits' } )
		).toBeVisible();
		await everyWidth( page, 'dialog-trial-gate', who );
		await cancelDialog( page );

		// Free words for one of the two pages: the free run on offer.
		onLab(
			'$fake->set_allowance_state( null ); $fake->set_balance( 0, 40 ); ( new \\SiteChorus\\Sources\\UnSpar\\UnSparService() )->try_check();'
		);
		await openFromTranslations( page, list, 2 );
		await dialog( page ).locator( 'input[value="unspar"]' ).check();
		await expect( primary( page ) ).toHaveText(
			'Translate 1 post for free',
			{ timeout: 30_000 }
		);
		await expect(
			dialog( page ).getByRole( 'button', {
				name: 'Buy 1 credit and translate both',
			} )
		).toBeVisible();
		await everyWidth( page, 'dialog-free-run', who );

		// "Buy 1 credit and translate both": the purchase tab closes, the
		// dialog waits for the credits of the run the person confirmed.
		const [ purchase ] = await Promise.all( [
			context.waitForEvent( 'page' ),
			dialog( page )
				.getByRole( 'button', {
					name: 'Buy 1 credit and translate both',
				} )
				.click(),
		] );
		await purchase.close();
		await page.bringToFront();
		await expect( callout ).toContainText(
			'Waiting for your purchase in the other tab. This updates by itself.'
		);
		await everyWidth( page, 'dialog-buying', who );

		// The credits arrive and the run starts by itself. The runs wait for
		// WP-CLI, one batch per read; the second page comes six seconds after
		// the first, so the dialog can be seen with one page done.
		holdRuns( 'block', true );
		setSpeed( { batch_seconds: 6 } );
		const [ started ] = await Promise.all( [
			page.waitForResponse(
				( response ) =>
					response.request().method() === 'POST' &&
					/jobs(\?|$)|jobs&|%2Fjobs$/.test( response.url() ) &&
					! /estimate/.test( response.url() ),
				{ timeout: 30_000 }
			),
			Promise.resolve( onLab( '$fake->add_credits( 25 );' ) ),
		] );
		const job = ( await started.json() ).job.id;
		await expect( dialog( page ) ).toContainText(
			'Translating 2 posts into French. 0 of 2 done.'
		);
		await everyWidth( page, 'dialog-running', who );

		const jobScreen = await context.newPage();
		await jobScreen.goto(
			site( 'block' ).at(
				`/wp-admin/admin.php?page=sitechorus-jobs&job=${ job }`
			)
		);
		await expect(
			jobScreen.locator( '.wrap.sitechorus-admin' )
		).toContainText( 'UnSpar, economy quality' );
		await everyWidth( jobScreen, 'job-running', who );

		// The first page is done, the second waits.
		await workUntil( job, ( items ) =>
			items.some( ( item ) => item.status === 'done' )
		);
		setSpeed( { stall: true } );
		await expect(
			dialog( page ).locator( '.sc-translate-lines li' )
		).toHaveCount( 1, { timeout: 20_000 } );
		await expect(
			dialog( page ).locator( '.sc-translate-lines li' ).first()
		).toContainText( /^Done: .+ · Open/ );
		await expect( dialog( page ) ).toContainText( '1 of 2 done.' );
		await everyWidth( page, 'dialog-first-page', who );
		await jobScreen.reload();
		await everyWidth( jobScreen, 'job-first-page', who );

		// Done, with what it cost.
		setSpeed( null );
		holdRuns( 'block', false );
		await expectAllDone( page, 2 );
		await expect(
			dialog( page ).locator( '[data-sitechorus-cost]' )
		).toHaveText( /^[\d,]+ words, \d+ credits?( \(free start\))?\.$/ );
		await everyWidth( page, 'dialog-done', who );
		await jobScreen.reload();
		await expect( jobScreen.locator( '.sc-head .sc-chip' ) ).toHaveText(
			'Done'
		);
		await everyWidth( jobScreen, 'job-done', who );
		await closeDialog( page );

		// A part that lost its link markers: one item fails, one is done.
		onLab( '$fake->fail_segment( "/title/", "placeholder_mismatch", 1 );' );
		await openFromTranslations( page, missingPosts( 'fr', failing ), 2 );
		await expect( primary( page ) ).toHaveText( 'Translate 2 posts', {
			timeout: 30_000,
		} );
		await primary( page ).click();
		// The run ends with one item done and one failed.
		await expect(
			dialog( page ).getByRole( 'link', { name: 'Open the run' } )
		).toBeVisible( { timeout: 90_000 } );
		await expect(
			dialog( page ).locator( '[data-sitechorus-progress]' )
		).toContainText( ': 1 of 2 done, 1 failed.' );
		// UnSpar translated the failed part too, so the sentence claims no more than the charge.
		await expect(
			dialog( page ).locator( '[data-sitechorus-cost]' )
		).toHaveText( /^\d+ credits? charged for this run\.$/ );
		await expect(
			dialog( page ).locator( '.sc-translate-failed' )
		).toHaveCount( 1 );
		await expect(
			dialog( page ).locator( '.sc-translate-failed' )
		).toContainText(
			// The title has no link or formatting, so the sentence cannot say which one UnSpar lost.
			new RegExp(
				`^Failed: ${ failing } one\\. Links or formatting in 1 part got lost in the translation\\.`
			)
		);
		await expect(
			dialog( page )
				.locator( '.sc-translate-lines li' )
				.filter( { hasText: /^Done: / } )
		).toContainText( `${ failing } two` );
		await everyWidth( page, 'dialog-failed-item', who );
		const failedRun = await dialog( page )
			.getByRole( 'link', { name: 'Open the run' } )
			.getAttribute( 'href' );
		await closeDialog( page );
		await jobScreen.goto( new URL( failedRun, site( 'block' ).url ).href );
		await expect(
			jobScreen.locator( '.wrap.sitechorus-admin' )
		).toContainText(
			'Links or formatting in 1 part got lost in the translation.'
		);
		await expect( jobScreen.locator( '.sc-intro' ) ).toContainText(
			'1 item translated, 1 failed. Estimated 1 credit, charged 1'
		);
		await expect(
			jobScreen.getByRole( 'button', { name: 'Retry 1 failed item' } ).or(
				jobScreen.getByRole( 'link', {
					name: 'Retry 1 failed item',
				} )
			)
		).toBeVisible();
		await expect(
			jobScreen.getByRole( 'link', { name: 'Edit by hand' } )
		).toBeVisible();
		await everyWidth( jobScreen, 'job-failed-item', who );
		await jobScreen.close();

		// A selection with a language UnSpar does not translate (Arabic):
		// the live Overview's Translate card, for everything missing.
		liveOverview( true );
		try {
			await page.goto(
				site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus' )
			);
			await page
				.locator( '.sc-card' )
				.filter( {
					has: page.locator( '#sitechorus-translate-title' ),
				} )
				.getByRole( 'link', { name: 'Translate…' } )
				.click();
			// UnSpar stays a choice for the others, and one line names Arabic.
			await dialog( page ).locator( 'input[value="unspar"]' ).check();
			await expect( unsparCard( page ) ).toContainText(
				'UnSpar does not translate into Arabic yet, so Arabic is left out of this run.'
			);
			await expect( unsparCard( page ) ).not.toHaveClass(
				/sc-choice--off/
			);
			await expect( primary( page ) ).toBeEnabled( { timeout: 30_000 } );
			await everyWidth( page, 'dialog-unsupported-language', who );
		} finally {
			liveOverview( false );
		}

		// The connection ended: greyed again, with "Connect UnSpar".
		onLab( '$connection->end( "expired" );' );
		await openFromTranslations( page, missingPosts( 'fr', spare ), 1 );
		await expect( unsparCard( page ) ).toContainText(
			'The UnSpar connection ended.'
		);
		await expect(
			unsparCard( page ).getByRole( 'button', { name: 'Connect UnSpar' } )
		).toBeVisible();
		await everyWidth( page, 'dialog-connection-ended', who );
	} );
}

test( '"Translate this part" with UnSpar and Standard quality runs and applies the part', async ( {
	page,
} ) => {
	const parts = ( ...args ) =>
		labWp( 'block', [ 'eval-file', PARTS_SCENARIO, ...args ] ).trim();
	const ids = JSON.parse( parts( 'translated', 'de' ) );
	const post = String( ids.post );
	parts( 'hand', post, 'de', 'Gießen Sie früh', 'Morgens gießen, von Hand.' );
	parts( 'change', post, '1' );

	await logIn( page, 'block' );
	await connectOnTheCard( page );
	await page.goto(
		site( 'block' ).at(
			`/wp-admin/admin.php?page=sitechorus-compare&kind=post&id=${ post }&edition=de`
		)
	);
	const decision = page.locator( '.sc-part--decision' ).first();
	await expect( decision ).toBeVisible();
	await decision
		.getByRole( 'link', { name: /^Translate this part/ } )
		.click();
	await expect( dialog( page ) ).toContainText(
		'One part of "Watering tomatoes properly" into German.'
	);
	await dialog( page ).locator( 'input[value="unspar"]' ).check();
	await expect( primary( page ) ).toHaveText( 'Translate this part', {
		timeout: 30_000,
	} );
	await dialog( page )
		.getByRole( 'button', { name: 'Change quality' } )
		.click();
	await expect(
		dialog( page ).locator( '[data-sitechorus-estimate]' )
	).toContainText( 'Standard quality (with a review pass).', {
		timeout: 30_000,
	} );
	await expect( primary( page ) ).toBeEnabled( { timeout: 30_000 } );
	await expect(
		dialog( page ).locator( '[data-sitechorus-problem]' )
	).toHaveCount( 0 );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );

	await primary( page ).click();
	await expect(
		dialog( page ).locator( '.sc-translate-lines li' )
	).toHaveCount( 1, { timeout: 90_000 } );
	await expect(
		dialog( page ).locator( '.sc-translate-failed' )
	).toHaveCount( 0 );
	await expect(
		dialog( page ).locator( '[data-sitechorus-problem]' )
	).toHaveCount( 0 );
	const jobs = JSON.parse(
		onLab(
			'echo wp_json_encode( array_column( array_values( $fake->jobs() ), "quality" ) );'
		)
	);
	expect( jobs[ jobs.length - 1 ] ).toBe( 'standard' );
	await closeDialog( page );

	await page.goto(
		site( 'block' ).at(
			`/wp-admin/admin.php?page=sitechorus-compare&kind=post&id=${ post }&edition=de`
		)
	);
	await expect( page.locator( 'nav.sc-chips' ) ).toContainText(
		'Needs a decision 0'
	);
	expect(
		labWp( 'block', [
			'post',
			'get',
			String( ids.translation ),
			'--field=post_content',
		] )
	).toContain(
		'[German] Tomatoes need a lot of water, but at the right time. Water them in the morning, not in the evening.'
	);
} );

test( 'a refused request shows a plain sentence with the code for support, never the validation text', async ( {
	page,
} ) => {
	const word = tagged( 'Rowan' );
	makePosts( [ `${ word } jam` ] );
	await logIn( page, 'block' );
	await connectOnTheCard( page );
	await openFromTranslations( page, missingPosts( 'fr', word ), 1 );
	await expect( primary( page ) ).toHaveText( 'Translate 1 post', {
		timeout: 30_000,
	} );
	await page.route(
		( url ) =>
			/jobs(\?|$)|jobs&|%2Fjobs$/.test( url.href ) &&
			! /estimate/.test( url.href ),
		( route ) =>
			route.request().method() === 'POST'
				? route.fulfill( {
						status: 400,
						contentType: 'application/json',
						body: JSON.stringify( {
							code: 'sitechorus_invalid_parameter',
							message:
								'The request body is not valid: source_options is not a valid property of Object. Fix the parameters named in details and send the request again.',
							data: { status: 400 },
						} ),
					} )
				: route.continue()
	);
	await primary( page ).click();
	const callout = dialog( page ).locator( '[data-sitechorus-problem]' );
	await expect( callout ).toContainText(
		'SiteChorus could not start this. Reload the page and try again.'
	);
	await expect(
		callout.locator( '[data-sitechorus-error-code]' )
	).toHaveText( 'Error code for support: sitechorus_invalid_parameter' );
	await expect( callout ).not.toContainText( 'source_options' );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );
	await page.unrouteAll( { behavior: 'wait' } );
	await cancelDialog( page );
} );

test( 'cancelling on the consent page returns to the dialog with the sentence', async ( {
	page,
} ) => {
	const word = tagged( 'Damson' );
	makePosts( [ `${ word } gin` ] );
	await logIn( page, 'block' );
	const list = missingPosts( 'fr', word );
	await openFromTranslations( page, list, 1 );
	await unsparCard( page )
		.getByRole( 'button', { name: 'Connect UnSpar' } )
		.click();
	await expect( page ).toHaveURL( /\/fake-unspar\/mcp\/oauth\/authorize\?/ );
	await page.getByRole( 'button', { name: 'Cancel' } ).click();

	// Straight back to the filtered list, with the dialog open again.
	await page.waitForURL( /page=sitechorus-translations/, {
		timeout: 30_000,
	} );
	await expect( page ).not.toHaveURL( /sitechorus-unspar-callback/ );
	await expect( dialog( page ) ).toBeVisible( { timeout: 60_000 } );
	await expect(
		dialog( page ).locator( '[data-sitechorus-problem]' )
	).toContainText( 'You cancelled in UnSpar. Nothing was connected.' );
	await expect(
		unsparCard( page ).getByRole( 'button', { name: 'Connect UnSpar' } )
	).toBeVisible();
	await expect( unsparCard( page ) ).toHaveClass( /sc-choice--off/ );
	await expect( page ).not.toHaveURL( /resume=/ );
	await softly( () => expectAccessibleAdmin( page ), 'axe' );
	await everyWidth( page, 'dialog-cancelled', 'default' );
} );

test( '"Connect UnSpar" from the block editor with unsaved changes saves the post first and keeps the edit', async ( {
	page,
} ) => {
	const title = tagged( 'Wild garlic' );
	const post = editorScenario( 'block', 'post', 'en', title );
	const changed = `${ title } pesto`;
	const dialogs = [];
	page.on( 'dialog', async ( shown ) => {
		dialogs.push( shown.type() );
		await shown.accept();
	} );
	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at( `/wp-admin/post.php?post=${ post }&action=edit` )
	);
	const row = page.locator(
		'.components-panel__body.sitechorus-editor-panel .sitechorus-editor-panel__row[data-edition="de"]'
	);
	await expect( row ).toBeVisible( { timeout: 60_000 } );

	// An edit the person has not saved yet.
	await page.evaluate( ( next ) => {
		window.wp.data.dispatch( 'core/editor' ).editPost( { title: next } );
	}, changed );
	expect(
		await page.evaluate( () =>
			window.wp.data.select( 'core/editor' ).isEditedPostDirty()
		)
	).toBe( true );

	await row.getByRole( 'button', { name: 'Translate… into German' } ).click();
	await expect( dialog( page ) ).toBeVisible();
	await connectFromDialog(
		page,
		new RegExp( `post\\.php\\?post=${ post }&action=edit` )
	);
	await expectUnSparEstimate( page, 'Translate 1 post' );

	expect( dialogs, 'No "Leave site?" on the way to UnSpar' ).toEqual( [] );
	expect(
		labWp( 'block', [ 'post', 'get', post, '--field=post_title' ] ).trim()
	).toBe( changed );
	expect(
		await page.evaluate( () =>
			window.wp.data
				.select( 'core/editor' )
				.getEditedPostAttribute( 'title' )
		)
	).toBe( changed );
	await cancelDialog( page );
} );

test( 'a selection with one language UnSpar does not translate runs UnSpar for the others and names the one left out', async ( {
	page,
} ) => {
	const word = tagged( 'Sorrel' );
	const [ post ] = makePosts( [ `${ word } soup` ] );
	await logIn( page, 'block' );
	await connectOnTheCard( page );
	await page.goto( site( 'block' ).at( TRANSLATIONS ) );
	await page.evaluate(
		( [ id, title ] ) =>
			window.sitechorus.translate.open( {
				selection: { objects: [ { kind: 'post', id } ] },
				editions: [ 'de', 'ar' ],
				title,
			} ),
		[ post, `${ word } soup` ]
	);
	await expect( dialog( page ) ).toBeVisible();
	await dialog( page ).locator( 'input[value="unspar"]' ).check();
	await expect( unsparCard( page ) ).toContainText(
		'UnSpar does not translate into Arabic yet, so Arabic is left out of this run.'
	);
	await expect( unsparCard( page ) ).not.toHaveClass( /sc-choice--off/ );
	await expect(
		dialog( page ).locator( '.sc-translate-what' )
	).toContainText( 'into German.' );
	await expect( primary( page ) ).toHaveText( 'Translate 1 post', {
		timeout: 30_000,
	} );
	await primary( page ).click();
	await expect( dialog( page ) ).toContainText(
		/Translating 1 post into German\./
	);
	await expectAllDone( page, 1 );
	await closeDialog( page );

	const members = JSON.parse(
		labWp( 'block', [
			'eval',
			`$sync = new \\SiteChorus\\Sync\\Sync(); echo wp_json_encode( array( "de" => null !== $sync->member_for( ${ post }, "de" ), "ar" => null !== $sync->member_for( ${ post }, "ar" ) ) );`,
		] )
	);
	expect( members ).toEqual( { de: true, ar: false } );
} );

test( "the dialog's page without JavaScript connects UnSpar, shows the estimate and starts the run @no-js", async ( {
	page,
} ) => {
	const word = tagged( 'Sorrel' );
	makePosts( [ `${ word } soup`, `${ word } salad` ] );
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( missingPosts( 'fr', word ) ) );
	const boxes = page.locator( 'input[name="rows[]"]' );
	await expect( boxes ).toHaveCount( 2 );
	await boxes.nth( 0 ).check();
	await boxes.nth( 1 ).check();
	await page.locator( '#sitechorus-bulk' ).selectOption( 'translate' );
	await Promise.all( [
		page.waitForURL( /view=translate&objects=/ ),
		page.getByRole( 'button', { name: 'Apply' } ).click(),
	] );
	await expect( page.locator( '.sc-translate-what' ) ).toHaveText(
		'2 posts into French.'
	);

	// UnSpar is greyed, with its own "Connect UnSpar" button in the form.
	const card = page.locator( '[data-sitechorus-source="unspar"]' );
	await expect( card ).toHaveClass( /sc-choice--off/ );
	await softly(
		() => expectAccessibleWithoutScripts( page, [ '.sitechorus-admin' ] ),
		'axe'
	);
	await card.getByRole( 'button', { name: 'Connect UnSpar' } ).click();
	await expect( page ).toHaveURL( /\/fake-unspar\/mcp\/oauth\/authorize\?/ );
	await page.getByRole( 'button', { name: 'Connect site' } ).click();
	await expect(
		page.getByText(
			'Connected to UnSpar (Birkenhof). 25 credits. Taking you back…'
		)
	).toBeVisible();
	// The meta refresh brings the page back with UnSpar chosen.
	await page.waitForURL( /view=translate.*resume=/, { timeout: 30_000 } );
	await expect(
		page.locator( 'input[name="source"][value="unspar"]' )
	).toBeChecked();
	await expect( page.locator( '.sc-translate-estimate' ) ).toContainText(
		'Economy quality (one pass).'
	);
	await expect( page.locator( '.sc-translate-estimate' ) ).toContainText(
		/of your 25\./
	);
	await expect( page.locator( '.sc-dialog-foot' ) ).toContainText(
		'Only the texts of these items go to UnSpar, with your glossary and translation notes, already for the estimate. Nothing is charged until you click Translate.'
	);
	await expectOnePrimary( page );
	await softly(
		() => expectAccessibleWithoutScripts( page, [ '.sitechorus-admin' ] ),
		'axe'
	);

	await Promise.all( [
		page.waitForURL( /page=sitechorus-jobs&job=.*notice=started/ ),
		page.getByRole( 'button', { name: 'Translate 2 posts' } ).click(),
	] );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'The run started.'
	);
	await expect( page.locator( '.wrap.sitechorus-admin' ) ).toContainText(
		'UnSpar, economy quality'
	);
	const job = new URL( page.url() ).searchParams.get( 'job' );
	setSpeed( { batch_seconds: 0 } );
	await workUntil(
		job,
		( items ) =>
			items.length > 0 &&
			items.every( ( item ) => item.status === 'done' )
	);
	await Promise.all( [
		page.waitForURL( /page=sitechorus-jobs&job=/ ),
		page.getByRole( 'link', { name: 'Refresh' } ).click(),
	] );
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done' );
	await softly(
		() => expectAccessibleWithoutScripts( page, [ '.sitechorus-admin' ] ),
		'axe'
	);
} );

test( "without JavaScript the dialog's page names reused texts, and a paused run says why on Jobs, its screen and the Overview @no-js", async ( {
	page,
} ) => {
	const again = tagged( 'Chervil' );
	const [ post ] = makePosts( [ `${ again } butter` ] );
	const word = tagged( 'Lovage' );
	const posts = makePosts( [ `${ word } one`, `${ word } two` ] );
	onLab(
		'( new \\SiteChorus\\Sources\\UnSpar\\UnSparService() )->connect_with_key( \\SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), $fake->add_key(), false );'
	);
	await logIn( page, 'block' );
	const accessible = () =>
		softly(
			() =>
				expectAccessibleWithoutScripts( page, [ '.sitechorus-admin' ] ),
			'axe'
		);

	// The estimate on the dialog's page.
	leaveReceivedTexts( post );
	await page.goto( site( 'block' ).at( missingPosts( 'fr', again ) ) );
	await page.locator( 'input[name="rows[]"]' ).check();
	await page.locator( '#sitechorus-bulk' ).selectOption( 'translate' );
	await Promise.all( [
		page.waitForURL( /view=translate&objects=/ ),
		page.getByRole( 'button', { name: 'Apply' } ).click(),
	] );
	await page.goto( `${ page.url() }&source=unspar` );
	await expect( page.locator( '[data-sitechorus-estimate]' ) ).toContainText(
		REUSED
	);
	await accessible();

	// A run that pauses: the list, the run's screen and the Overview say why.
	holdRuns( 'block', true );
	setSpeed( { batch_seconds: 0, outage: true } );
	const job = startInTerminal( posts );
	await workUntilPaused( job );
	await page.goto( site( 'block' ).at( JOBS ) );
	await expect(
		page.locator( 'tbody tr' ).first().locator( '.sc-paused' )
	).toHaveText( PAUSED );
	await accessible();
	await page.goto( site( 'block' ).at( `${ JOBS }&job=${ job }` ) );
	await expect( page.locator( '.sc-intro' ) ).toContainText( PAUSED );
	await accessible();
	clearAttention( 'block' );
	liveOverview( true );
	try {
		await page.goto( site( 'block' ).at( OVERVIEW ) );
		await expect( page.locator( '.wrap.sitechorus-admin' ) ).toContainText(
			'A run into French is paused: UnSpar cannot translate right now. It goes on by itself when UnSpar works again.'
		);
		await accessible();
	} finally {
		liveOverview( false );
	}

	// "Refresh" shows that the run went on.
	endOutage( job );
	await workUntil(
		job,
		( items ) =>
			items.length > 0 &&
			items.every( ( item ) => item.status === 'done' )
	);
	await page.goto( site( 'block' ).at( `${ JOBS }&job=${ job }` ) );
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done' );
	await expect( page.locator( '.wrap.sitechorus-admin' ) ).not.toContainText(
		'Paused'
	);
} );
