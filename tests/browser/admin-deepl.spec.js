/**
 * DeepL on the block lab, through the fake DeepL inside the lab
 * (tools/lab/fake-deepl.php: the tests' FakeDeepL answers in the WordPress
 * process and accepts the documented test keys):
 *
 * - the card in Settings → Translation sources: a key DeepL refuses marks
 *   the field and leaves the rest of the tab as it was; the Free test key
 *   saves with the card's own "Save key" and "DeepL accepted the key.
 *   480,000 characters left on your DeepL plan."; "Test"; "Replace key"
 *   with the paid test key; "Remove key", which asks in place; the key is
 *   never written into the page;
 * - a key DeepL stops accepting: "Test" turns the card to "Key not
 *   working" with "Replace key", which brings it back;
 * - every state of the card (not set up, a refused key in the field, ready
 *   with the Free key and with the paid key, key not working, key
 *   unreadable, and automatic updates waiting for a key) at 390, 768 and
 *   1440 px, in the default and the Midnight colour scheme, with axe;
 * - the Translate dialog with DeepL: its card, the estimate in characters
 *   with what is left on the plan, the amber warning when a run needs more
 *   than is left, the footer line, and a run whose characters the Jobs
 *   screen and Activity show; without a key the card is greyed with "Set
 *   up", and a translator who may not manage SiteChorus is told whom to
 *   ask; each state at the three widths, light and dark;
 * - with JavaScript off (`@no-js`): the key saves on the card, and the
 *   dialog's page shows DeepL's estimate and starts the run.
 *
 * The lab's DeepL state is reset before each test and after the last one,
 * so the other specs find DeepL without a key.
 */
const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const {
	WIDTHS,
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	expectOnePrimary,
	labWp,
	logIn,
	runQueue,
	screenshot,
	screenshotsWanted,
	site,
} = require( './support' );

test.describe.configure( { timeout: 300_000 } );

const SOURCES = '/wp-admin/admin.php?page=sitechorus-settings&tab=sources';
const TRANSLATIONS = '/wp-admin/admin.php?page=sitechorus-translations';
const CARD = 'section.sc-deepl';
const DIALOG = '.components-modal__frame.sitechorus-translate';
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];

// The fake's test keys (tools/lab/fake-deepl.php): a Free key whose plan
// used 20,000 of 500,000 characters, and a paid key without a limit.
const FREE_KEY = 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b3f9a:fx';
const PAID_KEY = 'b2c3d4e5-f6a7-4b8c-9d0e-1f2a3b4c7c2e';
const SAVED_FREE =
	'DeepL accepted the key. 480,000 characters left on your DeepL plan.';
const SAVED_PAID =
	'DeepL accepted the key. Your DeepL plan has no character limit.';
const SENT =
	'Only the texts of these items are sent, with your glossary and translation notes. No text is sent until you click Translate.';

/**
 * Run PHP on the block lab with the fake DeepL at hand.
 *
 * @param {string} php Code; `$fake` is the fake DeepL.
 * @return {string} What it printed.
 */
function onLab( php ) {
	return labWp( 'block', [
		'eval',
		`$fake = sitechorus_lab_fake_deepl(); ${ php }`,
	] );
}

/**
 * Stops DeepL runs still working, forgets the key, turns automatic
 * updates with DeepL off and starts the fake DeepL afresh.
 */
function resetDeepL() {
	labWp( 'block', [
		'eval',
		`$service = new \\SiteChorus\\Jobs\\JobService();
		foreach ( $service->list( \\SiteChorus\\Security\\Actor::system(), null, 100, null )['items'] as $job ) {
			if ( 'deepl' === $job['source'] && in_array( $job['status'], array( 'queued', 'running' ), true ) ) {
				try {
					$service->cancel( \\SiteChorus\\Security\\Actor::system(), (string) $job['id'], false );
				} catch ( \\Throwable $error ) {
					unset( $error );
				}
			}
		}
		( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::system(), "deepl", array( "auto_update" => false ), false );
		delete_option( "sitechorus_deepl" );
		delete_option( "sitechorus_lab_fake_deepl" );
		delete_option( "sitechorus_lab_fake_deepl_mode" );`,
	] );
}

/**
 * Save a key as the lab's administrator, as "Save key" does.
 *
 * @param {string} key Key.
 */
function saveKey( key = FREE_KEY ) {
	labWp( 'block', [
		'eval',
		`( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::user( (int) get_user_by( "login", "admin" )->ID ), "deepl", array( "api_key" => "${ key }" ), false );`,
	] );
}

/**
 * The plan of the Free test key: this many characters used of 500,000.
 * The plan changes later, so a minute passes for the site's last answer
 * about it (`letAMinutePass()`), and the next estimate asks DeepL again.
 *
 * @param {number} used Characters used.
 */
function useFreePlan( used ) {
	onLab( `$fake->set_usage( "${ FREE_KEY }", ${ used }, 500000 );` );
	letAMinutePass();
}

/**
 * Let a minute pass for the plan's use as the site stored it: its last
 * answer and its last try become older than
 * `DeepLSource::USAGE_REUSE_SECONDS`, so the next estimate asks DeepL
 * again instead of reusing them, as `FakeDeepL::let_a_minute_pass()` does
 * in the integration tests.
 */
function letAMinutePass() {
	labWp( 'block', [
		'eval',
		`$option = \\SiteChorus\\Sources\\DeepL\\Account::OPTION;
		$stored = get_option( $option );
		if ( is_array( $stored ) ) {
			$before = gmdate( 'Y-m-d\\TH:i:s\\Z', time() - \\SiteChorus\\Sources\\DeepL\\DeepLSource::USAGE_REUSE_SECONDS - 1 );
			if ( is_array( $stored['usage'] ?? null ) ) {
				$stored['usage']['checked_at'] = $before;
			}
			if ( isset( $stored['usage_asked_at'] ) ) {
				$stored['usage_asked_at'] = $before;
			}
			update_option( $option, $stored, false );
		}`,
	] );
}

/**
 * English posts missing in every other language, each with a short text
 * of its own.
 *
 * @param {string[]} titles Titles.
 * @return {number[]} Post IDs.
 */
function makePosts( titles ) {
	const payload = Buffer.from(
		JSON.stringify(
			titles.map( ( title ) => ( {
				title,
				content: `<!-- wp:paragraph --><p>${ title } grows by the shed, and its leaves turn yellow when the first frost settles on the beds near the old stone wall.</p><!-- /wp:paragraph -->`,
			} ) )
		)
	).toString( 'base64' );
	return JSON.parse(
		labWp( 'block', [
			'eval',
			`$ids = array();
			foreach ( json_decode( base64_decode( '${ payload }' ), true ) as $post ) {
				$ids[] = \\SiteChorus\\Editions\\EditionContext::creating_in(
					'en',
					static fn () => wp_insert_post(
						array(
							'post_title'   => $post['title'],
							'post_status'  => 'publish',
							'post_author'  => 1,
							'post_content' => $post['content'],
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
 * A word that names one test's posts, so its filter finds only them.
 *
 * @param {string} word The test's word.
 * @return {string} The word with a suffix of this run.
 */
function tagged( word ) {
	return `${ word }${ Date.now().toString( 36 ) }`;
}

/**
 * Translations filtered to the posts missing in French whose title has the
 * word.
 *
 * @param {string} word Search word.
 * @return {string} Address.
 */
function missingInFrench( word ) {
	return `${ TRANSLATIONS }&edition=fr&status=missing&type=post%3Apost&search=${ word }`;
}

/**
 * Opens the Translate dialog from Translations for every listed row.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          word The test's word.
 * @param {number}                          rows Rows the list must show.
 */
async function openDialog( page, word, rows ) {
	await page.goto( site( 'block' ).at( missingInFrench( word ) ) );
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
	await expect( page.locator( DIALOG ) ).toBeVisible();
}

/**
 * DeepL's card in the Translate dialog.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The card.
 */
function dialogCard( page ) {
	return page
		.locator( DIALOG )
		.locator( 'label.sc-choice' )
		.filter( { has: page.locator( 'input[value="deepl"]' ) } );
}

/**
 * Chooses a source in the dialog and waits for its estimate.
 *
 * @param {import('@playwright/test').Page} page   Page.
 * @param {string}                          source Source ID.
 */
async function choose( page, source ) {
	await page
		.locator( DIALOG )
		.locator( `input[value="${ source }"]` )
		.check();
	await expect(
		page.locator( DIALOG ).locator( '[data-sitechorus-estimate]' )
	).toBeVisible( { timeout: 20_000 } );
}

/**
 * Axe on the card, or the open dialog, in the Midnight scheme. WordPress's
 * own buttons there (red #e14d43) fall short of 4.5:1 on every admin
 * screen; that palette is WordPress's, so buttons are left out and
 * everything else is checked.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectAccessibleInMidnight( page ) {
	const scope = ( await page.locator( DIALOG ).count() ) ? DIALOG : CARD;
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
		results.violations.map( ( violation ) => violation.id ),
		`axe on ${ scope } in Midnight`
	).toEqual( [] );
	await expectOnePrimary( page );
}

/**
 * Axe for the colour scheme, no sideways scrolling, and a screenshot when
 * wanted, at the width the page has now.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          who  `default` or `dark`.
 * @param {string}                          name Screenshot name.
 */
async function checkState( page, who, name ) {
	if ( who === 'dark' ) {
		await expectAccessibleInMidnight( page );
	} else {
		await expectAccessibleAdmin( page );
	}
	const overflow = await page.evaluate(
		() =>
			document.documentElement.scrollWidth >
			document.documentElement.clientWidth
	);
	expect( overflow, `${ name }: no sideways scrolling` ).toBe( false );
	if ( screenshotsWanted() ) {
		await screenshot( page, name );
	}
}

test.beforeEach( () => {
	resetDeepL();
} );

test.afterAll( () => {
	resetDeepL();
} );

test( 'a key is added with "Save key", tested, replaced and removed, and a refused key leaves the rest of the tab as it was', async ( {
	page,
} ) => {
	const capBefore = labWp( 'block', [
		'eval',
		'echo wp_json_encode( ( new \\SiteChorus\\Settings\\SettingsStore() )->get()->monthly_cap( "wordpress-ai" ) );',
	] ).trim();

	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( SOURCES ) );
	const card = page.locator( CARD );
	await expect( card ).toHaveAttribute( 'data-sitechorus-deepl', 'none' );
	await expect( card ).toContainText( 'Not set up' );
	await expect( card ).toContainText(
		'Translates with your own DeepL API key, Free or paid. DeepL counts the characters of each run against your DeepL plan.'
	);
	await expect( card.getByLabel( 'DeepL API key' ) ).toHaveAttribute(
		'type',
		'password'
	);
	await expect(
		card.getByLabel( 'DeepL API key' )
	).toHaveAccessibleDescription(
		'Find it in your DeepL account under API keys. Free and paid keys both work.'
	);
	await expect( card ).toContainText(
		"DeepL gets the texts you translate and the title of their page, with your glossary and translation notes. The texts of a page's images go along when they are included."
	);
	await expect( card.getByRole( 'link', { name: /Terms/ } ) ).toHaveAttribute(
		'href',
		'https://www.deepl.com/pro-license'
	);
	await expect(
		card.getByRole( 'link', { name: /Privacy/ } )
	).toHaveAttribute( 'href', 'https://www.deepl.com/privacy' );
	await expectAccessibleAdmin( page );

	// A key DeepL refuses, with a change on another card: nothing is saved.
	await page
		.getByRole( 'region', { name: 'WordPress AI', exact: true } )
		.getByLabel( 'Monthly cap' )
		.fill( '4321' );
	await card.getByLabel( 'DeepL API key' ).fill( 'wrong-key:fx' );
	await card.getByRole( 'button', { name: 'Save key' } ).click();
	await expect( page.locator( CARD ) ).toContainText(
		'DeepL did not accept this key. Copy it again from your DeepL account, under API keys.'
	);
	await expect(
		page.locator( CARD ).getByLabel( 'DeepL API key' )
	).toHaveAttribute( 'aria-invalid', 'true' );
	await expect(
		page.locator( CARD ).getByLabel( 'DeepL API key' )
	).toHaveValue( '' );
	expect( await page.content() ).not.toContain( 'wrong-key' );
	expect(
		labWp( 'block', [
			'eval',
			'echo wp_json_encode( ( new \\SiteChorus\\Settings\\SettingsStore() )->get()->monthly_cap( "wordpress-ai" ) );',
		] ).trim(),
		'The cap typed on the WordPress AI card was not saved.'
	).toBe( capBefore );
	await expect( page.locator( CARD ) ).toHaveAttribute(
		'data-sitechorus-deepl',
		'none'
	);
	await expectAccessibleAdmin( page );

	// The Free test key saves on its own.
	await page.goto( site( 'block' ).at( SOURCES ) );
	await page.locator( CARD ).getByLabel( 'DeepL API key' ).fill( FREE_KEY );
	await Promise.all( [
		page.waitForURL( /notice=deepl_key_saved/ ),
		page
			.locator( CARD )
			.getByRole( 'button', { name: 'Save key' } )
			.click(),
	] );
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		SAVED_FREE
	);
	await expect( card ).toHaveAttribute( 'data-sitechorus-deepl', 'ok' );
	await expect( card ).toContainText( 'Ready' );
	await expect( card.locator( '[data-sitechorus-deepl-key]' ) ).toHaveText(
		'Saved key ending in 3f9a (DeepL API Free)'
	);
	await expect( card.locator( '[data-sitechorus-deepl-use]' ) ).toHaveText(
		'480,000 of 500,000 characters left, checked just now.'
	);
	await expect( card.getByLabel( 'Monthly cap' ) ).toBeVisible();
	await expect(
		card.getByLabel( 'Keep translations up to date automatically' )
	).toBeVisible();
	await expect(
		card.locator( '[data-sitechorus-deepl-notes]' )
	).toContainText( 'For French, DeepL follows' );
	expect( await page.content() ).not.toContain( FREE_KEY );
	await expectAccessibleAdmin( page );

	// "Test" reads the plan's use again.
	useFreePlan( 30000 );
	await card.getByRole( 'button', { name: 'Test DeepL' } ).click();
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'DeepL accepted the key. 470,000 characters left on your DeepL plan.'
	);
	await expect(
		page.locator( CARD ).locator( '[data-sitechorus-deepl-use]' )
	).toHaveText( '470,000 of 500,000 characters left, checked just now.' );

	// "Replace key" with the paid test key.
	await page.goto( site( 'block' ).at( SOURCES ) );
	await card.locator( 'details.sc-deepl-replace summary' ).click();
	await card.getByLabel( 'DeepL API key' ).fill( PAID_KEY );
	await Promise.all( [
		page.waitForURL( /notice=deepl_key_saved/ ),
		card
			.locator( 'details.sc-deepl-replace' )
			.getByRole( 'button', { name: 'Save key' } )
			.click(),
	] );
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		SAVED_PAID
	);
	await expect( card.locator( '[data-sitechorus-deepl-key]' ) ).toHaveText(
		'Saved key ending in 7c2e'
	);
	await expect( card.locator( '[data-sitechorus-deepl-use]' ) ).toHaveText(
		'Your DeepL plan has no character limit, checked just now.'
	);
	expect( await page.content() ).not.toContain( PAID_KEY );

	// "Remove key" asks in place and says what happens.
	const remove = card.locator( '[data-sitechorus-deepl-remove]' );
	await remove.locator( 'summary' ).click();
	await expect( remove ).toContainText(
		'SiteChorus forgets the key. Glossaries it made in your DeepL account stay there. Translations already in the site stay.'
	);
	await expectAccessibleAdmin( page );
	await Promise.all( [
		page.waitForURL( /notice=deepl_key_removed/ ),
		remove.getByRole( 'button', { name: 'Remove key' } ).click(),
	] );
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'SiteChorus forgot the DeepL key. Translations already in your site stay.'
	);
	await expect( card ).toHaveAttribute( 'data-sitechorus-deepl', 'none' );
	await expect( card ).toContainText( 'Not set up' );

	// Activity names each change and never the key.
	await page.goto(
		site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus-activity' )
	);
	const activity = page.locator( '.wrap.sitechorus-admin' );
	await expect( activity ).toContainText( 'added a DeepL key' );
	await expect( activity ).toContainText( 'replaced the DeepL key' );
	await expect( activity ).toContainText( 'removed the DeepL key' );
	expect( await page.content() ).not.toContain( FREE_KEY );
} );

test( 'a key DeepL stops accepting turns the card to "Key not working", and "Replace key" brings it back', async ( {
	page,
} ) => {
	saveKey();
	onLab( `$fake->revoke_key( "${ FREE_KEY }" );` );

	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( SOURCES ) );
	const card = page.locator( CARD );
	// Opening the tab asks DeepL nothing, so the card shows what it last knew.
	await expect( card ).toHaveAttribute( 'data-sitechorus-deepl', 'ok' );

	await card.getByRole( 'button', { name: 'Test DeepL' } ).click();
	await expect(
		page.locator( '.sitechorus-notice.notice-error' )
	).toContainText( 'Replace the key in Translation sources.' );
	await expect( card ).toHaveAttribute( 'data-sitechorus-deepl', 'refused' );
	await expect( card ).toContainText( 'Key not working' );
	await expect(
		card.locator( '[data-sitechorus-deepl-key-problem]' )
	).toHaveText( 'DeepL no longer accepts the saved key.' );
	await expect(
		card.getByRole( 'button', { name: 'Test DeepL' } )
	).toHaveCount( 0 );
	await expectAccessibleAdmin( page );

	await card.getByLabel( 'DeepL API key' ).fill( PAID_KEY );
	await Promise.all( [
		page.waitForURL( /notice=deepl_key_saved/ ),
		card.getByRole( 'button', { name: 'Replace key' } ).click(),
	] );
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		SAVED_PAID
	);
	await expect( card ).toHaveAttribute( 'data-sitechorus-deepl', 'ok' );
} );

test( 'every state of the card at three widths, light and dark, with axe', async ( {
	page,
} ) => {
	const states = [
		[ 'not-set-up', async () => {} ],
		[
			'refused-key',
			async () => {
				await page
					.locator( CARD )
					.getByLabel( 'DeepL API key' )
					.fill( 'wrong-key:fx' );
				await page
					.locator( CARD )
					.getByRole( 'button', { name: 'Save key' } )
					.click();
				await expect( page.locator( CARD ) ).toContainText(
					'DeepL did not accept this key.'
				);
			},
			// The refusal is the answer to the post; it is not loaded again.
			false,
		],
		[
			'ready-free',
			async () => {
				saveKey( FREE_KEY );
			},
		],
		[
			'ready-paid',
			async () => {
				saveKey( PAID_KEY );
			},
		],
		[
			'key-not-working',
			async () => {
				onLab( `$fake->revoke_key( "${ PAID_KEY }" );` );
				await page.goto( site( 'block' ).at( SOURCES ) );
				await page
					.locator( CARD )
					.getByRole( 'button', { name: 'Test DeepL' } )
					.click();
				await expect( page.locator( CARD ) ).toHaveAttribute(
					'data-sitechorus-deepl',
					'refused'
				);
			},
		],
		[
			'key-unreadable',
			async () => {
				resetDeepL();
				saveKey( FREE_KEY );
				labWp( 'block', [
					'eval',
					'$stored = get_option( "sitechorus_deepl" ); $stored["key"]["sealed"] = "not-a-sealed-key"; update_option( "sitechorus_deepl", $stored, false );',
				] );
			},
		],
		[
			'auto-update-waiting',
			async () => {
				resetDeepL();
				saveKey( FREE_KEY );
				labWp( 'block', [
					'eval',
					'$admin = \\SiteChorus\\Security\\Actor::user( (int) get_user_by( "login", "admin" )->ID ); $service = new \\SiteChorus\\Sources\\SourceService(); $service->update( $admin, "deepl", array( "auto_update" => true ), false ); $service->update( $admin, "deepl", array( "api_key" => null ), false );',
				] );
				await page.goto( site( 'block' ).at( SOURCES ) );
				await expect(
					page.locator(
						`${ CARD } [data-sitechorus-deepl-auto-update-waiting]`
					)
				).toContainText(
					'Automatic updates are on, but no DeepL key is saved. They wait until you add one.'
				);
			},
		],
	];

	for ( const who of [ 'default', 'dark' ] ) {
		resetDeepL();
		await page.context().clearCookies();
		await logIn( page, 'block', who );
		await page.setViewportSize( { width: 1440, height: 900 } );
		await page.goto( site( 'block' ).at( SOURCES ) );

		for ( const [ name, arrange, reload = true ] of states ) {
			await arrange();

			for ( const width of WIDTHS ) {
				await page.setViewportSize( { width, height: 900 } );
				if ( reload ) {
					await page.goto( site( 'block' ).at( SOURCES ) );
				}
				await expect( page.locator( CARD ) ).toBeVisible();
				await page.locator( CARD ).scrollIntoViewIfNeeded();
				await checkState(
					page,
					who,
					`deepl-${ name }-${ who }-${ width }`
				);
			}
		}

		await page.setViewportSize( { width: 1440, height: 900 } );
	}
} );

test( 'the Translate dialog with DeepL: the estimate in characters, the amber warning, and a run with its characters on Jobs and Activity', async ( {
	page,
} ) => {
	saveKey();
	const word = tagged( 'Quince' );
	const posts = makePosts( [ `${ word } jelly`, `${ word } paste` ] );

	await logIn( page, 'block' );
	await openDialog( page, word, 2 );
	const card = dialogCard( page );
	await expect( card ).toContainText( 'DeepL' );
	await expect( card ).toContainText( 'Uses your DeepL key.' );
	await choose( page, 'deepl' );
	const estimate = page
		.locator( DIALOG )
		.locator( '[data-sitechorus-estimate]' );
	await expect( estimate ).toContainText(
		/characters\. DeepL counts characters against your plan\. Your DeepL plan has 480,000 characters left\.$/
	);
	await expect( page.locator( DIALOG ) ).toContainText( SENT );
	await expect(
		page.locator( DIALOG ).locator( '[data-sitechorus-allowance]' )
	).toHaveCount( 0 );
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		await checkState( page, 'default', `deepl-dialog-estimate-${ width }` );
	}
	await page.setViewportSize( { width: 1440, height: 900 } );

	// Fewer characters left than the run needs: an amber warning, and the run may still start.
	useFreePlan( 499990 );
	await choose( page, 'manual' );
	await choose( page, 'deepl' );
	const warning = page
		.locator( DIALOG )
		.locator( '[data-sitechorus-allowance]' );
	await expect( warning ).toHaveClass( /sc-callout--warn/ );
	await expect( warning ).toContainText(
		/This run needs about [\d,]+ characters, but your DeepL plan has 10 left\. DeepL stops translating when they run out\./
	);
	await expect(
		page
			.locator( DIALOG )
			.getByRole( 'button', { name: 'Translate 2 posts' } )
	).toBeEnabled();
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		await checkState(
			page,
			'default',
			`deepl-dialog-over-allowance-${ width }`
		);
	}
	await page.setViewportSize( { width: 1440, height: 900 } );

	// Back to a plan with room, and the run.
	useFreePlan( 20000 );
	await choose( page, 'manual' );
	await choose( page, 'deepl' );
	await expect( warning ).toHaveCount( 0 );
	await page
		.locator( DIALOG )
		.getByRole( 'button', { name: 'Translate 2 posts' } )
		.click();
	runQueue( 'block' );
	await expect(
		page.locator( DIALOG ).locator( '[data-sitechorus-progress]' )
	).toContainText( '2 of 2 done.', { timeout: 60_000 } );
	await expect(
		page.locator( DIALOG ).locator( '.sc-translate-lines li' )
	).toHaveCount( 2 );
	await expect(
		page.locator( DIALOG ).locator( '.sc-translate-failed' )
	).toHaveCount( 0 );
	await checkState( page, 'default', 'deepl-dialog-done-1440' );

	// The fake translated into French: "[FR] " before each text.
	const titles = JSON.parse(
		labWp( 'block', [
			'eval',
			`$sync = new \\SiteChorus\\Sync\\Sync(); echo wp_json_encode( array_map( static function ( $id ) use ( $sync ) { $member = $sync->member_for( $id, "fr" ); return null === $member ? null : get_the_title( $member->ref->id ); }, ${ JSON.stringify( posts ) } ) );`,
		] )
	);
	expect( titles ).toEqual( [
		`[FR] ${ word } jelly`,
		`[FR] ${ word } paste`,
	] );

	// Jobs names DeepL and counts characters; so does Activity.
	await page.goto(
		site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus-jobs' )
	);
	const row = page
		.locator( 'table.sc-table tr' )
		.filter( { hasText: '2 posts into French with DeepL' } )
		.first();
	await expect( row ).toContainText( /[\d,]+ characters/ );
	await page.goto(
		site( 'block' ).at(
			'/wp-admin/admin.php?page=sitechorus-activity&kind=runs'
		)
	);
	await expect( page.locator( '.wrap.sitechorus-admin' ) ).toContainText(
		/DeepL translated 2 items into French\. [\d,]+ words, [\d,]+ characters\./
	);
} );

test( 'without a key the dialog greys DeepL with "Set up", and a translator is told whom to ask', async ( {
	page,
} ) => {
	const word = tagged( 'Medlar' );
	makePosts( [ `${ word } cheese` ] );

	for ( const who of [ 'default', 'dark' ] ) {
		await page.context().clearCookies();
		await logIn( page, 'block', who );
		await openDialog( page, word, 1 );
		const card = dialogCard( page );
		await expect( card ).toHaveClass( /sc-choice--off/ );
		await expect( card.locator( 'input[value="deepl"]' ) ).toBeDisabled();
		await expect( card ).toContainText(
			'Add your key in Translation sources.'
		);
		await expect(
			card.getByRole( 'link', { name: 'Set up' } )
		).toHaveAttribute( 'href', /page=sitechorus-settings&tab=sources/ );
		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await checkState(
				page,
				who,
				`deepl-dialog-no-key-${ who }-${ width }`
			);
		}
		await page.setViewportSize( { width: 1440, height: 900 } );
	}

	await page.context().clearCookies();
	await logIn( page, 'block', 'translator' );
	await openDialog( page, word, 1 );
	const card = dialogCard( page );
	await expect( card ).toHaveClass( /sc-choice--off/ );
	await expect( card ).toContainText(
		'Ask someone who manages SiteChorus to add a DeepL key.'
	);
	await expect( card.getByRole( 'link' ) ).toHaveCount( 0 );
	for ( const width of WIDTHS ) {
		await page.setViewportSize( { width, height: 900 } );
		await checkState(
			page,
			'default',
			`deepl-dialog-ask-someone-${ width }`
		);
	}
	await page.setViewportSize( { width: 1440, height: 900 } );
} );

test( "without JavaScript the key saves on the card, and the dialog's page shows the estimate and starts the run @no-js", async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( SOURCES ) );
	const card = page.locator( CARD );
	await card.getByLabel( 'DeepL API key' ).fill( FREE_KEY );
	await Promise.all( [
		page.waitForURL( /notice=deepl_key_saved/ ),
		card.getByRole( 'button', { name: 'Save key' } ).click(),
	] );
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		SAVED_FREE
	);
	await expect( card.locator( '[data-sitechorus-deepl-key]' ) ).toHaveText(
		'Saved key ending in 3f9a (DeepL API Free)'
	);
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	const word = tagged( 'Sloe' );
	makePosts( [ `${ word } gin`, `${ word } jam` ] );
	await page.goto( site( 'block' ).at( missingInFrench( word ) ) );
	const boxes = page.locator( 'input[name="rows[]"]' );
	await expect( boxes ).toHaveCount( 2 );
	await boxes.nth( 0 ).check();
	await boxes.nth( 1 ).check();
	await page.locator( '#sitechorus-bulk' ).selectOption( 'translate' );
	await Promise.all( [
		page.waitForURL( /view=translate&objects=/ ),
		page.getByRole( 'button', { name: 'Apply' } ).click(),
	] );
	const deepl = page
		.locator( 'label.sc-choice' )
		.filter( { has: page.locator( 'input[value="deepl"]' ) } );
	await expect( deepl ).toContainText( 'Uses your DeepL key.' );
	await deepl.locator( 'input[value="deepl"]' ).check();
	await Promise.all( [
		page.waitForURL( /view=translate/ ),
		page.getByRole( 'button', { name: 'Show the estimate' } ).click(),
	] );
	await expect(
		page.locator( 'input[name="source"][value="deepl"]' )
	).toBeChecked();
	await expect( page.locator( '.sc-translate-estimate' ) ).toContainText(
		'DeepL counts characters against your plan. Your DeepL plan has 480,000 characters left.'
	);
	await expect( page.locator( '.sc-dialog-foot' ) ).toContainText( SENT );
	await expectOnePrimary( page );
	await expectAccessibleWithoutScripts( page, [ '.sitechorus-admin' ] );

	await Promise.all( [
		page.waitForURL( /page=sitechorus-jobs&job=.*notice=started/ ),
		page.getByRole( 'button', { name: 'Translate 2 posts' } ).click(),
	] );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'The run started.'
	);
	runQueue( 'block' );
	await page.reload();
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done' );
	await expect( page.locator( '.wrap.sitechorus-admin' ) ).toContainText(
		/[\d,]+ characters/
	);
} );
