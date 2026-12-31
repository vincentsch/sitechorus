/**
 * Connecting UnSpar on the block lab, through the fake UnSpar inside the
 * lab (tools/lab/fake-unspar.php, its consent page and its in-process API):
 *
 * - "Connect UnSpar" → "Connect site" in the same tab → back on the card
 *   with "Connected to UnSpar (Birkenhof). 25 credits." and the
 *   team, credits, free words and this month's use;
 * - "Cancel" in UnSpar → straight back to the card with "You cancelled in
 *   UnSpar. Nothing was connected." (no holding page);
 * - a team key from the "Use a team API key instead" disclosure;
 * - "Disconnect" through its confirmation, back to "Not connected";
 * - every state of the card (not connected, connected, no credits, the
 *   free start under review, key, connection ended, a copied site,
 *   automatic updates on, and not connected with automatic updates still
 *   on) at 390, 768 and 1440 px, in the
 *   default and the Midnight colour scheme, with axe and the one-primary
 *   check;
 * - the card of a site whose site address and admin are on different
 *   hosts (the key field instead of "Connect UnSpar"), at the three widths,
 *   light and dark, with axe;
 * - with JavaScript off (`@no-js`): connecting and disconnecting.
 *
 * The lab's UnSpar state is reset before each test.
 */
const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const {
	WIDTHS,
	expectAccessibleAdmin,
	expectOnePrimary,
	labWp,
	logIn,
	screenshot,
	screenshotsWanted,
	site,
} = require( './support' );

test.describe.configure( { timeout: 300_000 } );

const SOURCES = '/wp-admin/admin.php?page=sitechorus-settings&tab=sources';
const WCAG = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];

/**
 * Axe on the card in the Midnight scheme. WordPress's own buttons there
 * (red #e14d43) fall short of 4.5:1 on every admin screen; that palette is
 * WordPress's, so the card's buttons are left out and everything else of
 * the card is checked.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectAccessibleCardInMidnight( page ) {
	const results = await new AxeBuilder( { page } )
		.include( CARD )
		.exclude( `${ CARD } .button` )
		.withTags( WCAG )
		.analyze();
	expect(
		results.violations.map( ( violation ) => violation.id ),
		'axe on the UnSpar card in Midnight'
	).toEqual( [] );
	await expectOnePrimary( page );
}
const CARD = 'section.sc-unspar';

/**
 * Forget the connection and start the fake UnSpar afresh.
 */
function resetUnSpar() {
	labWp( 'block', [
		'eval',
		'delete_option( "sitechorus_unspar" ); delete_option( "sitechorus_lab_fake_unspar" ); delete_option( "sitechorus_lab_fake_unspar_script" ); ( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::system(), "unspar", array( "auto_update" => false ), false );',
	] );
}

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
 * Connect by OAuth from the card, through the consent page.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function connectThroughConsent( page ) {
	await page.goto( site( 'block' ).at( SOURCES ) );
	await page
		.locator( CARD )
		.getByRole( 'button', { name: 'Connect UnSpar' } )
		.click();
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
	await expect( page ).toHaveURL( /tab=sources&notice=unspar_connected/, {
		timeout: 10_000,
	} );
}

test.beforeEach( () => {
	resetUnSpar();
} );

test.afterAll( () => {
	resetUnSpar();
} );

test( "connecting through UnSpar's consent page lands back on the card with the team", async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await connectThroughConsent( page );

	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'Connected to UnSpar (Birkenhof). 25 credits.'
	);
	const card = page.locator( CARD );
	await expect( card ).toHaveAttribute(
		'data-sitechorus-unspar',
		'connected'
	);
	await expect( card ).toContainText( 'Connected to UnSpar (Birkenhof) by' );
	await expect( card.locator( '.sc-unspar-facts' ) ).toContainText( '25' );
	await expect( card.locator( '.sc-unspar-facts' ) ).toContainText(
		'3,200free words left'
	);
	await expect( card.locator( '.sc-unspar-facts' ) ).toContainText(
		'12,400words this month · 7 credits'
	);
	await expect( card ).toContainText( 'Checked just now' );
	await expectAccessibleAdmin( page );

	// "Check again" reads the account again.
	onLab( '$fake->set_balance( 30 );' );
	await card.getByRole( 'button', { name: 'Check again UnSpar' } ).click();
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'UnSpar is ready.'
	);
	await expect(
		page.locator( CARD ).locator( '.sc-unspar-facts' )
	).toContainText( '30' );

	// Disconnect through its confirmation, once the admin script is ready.
	await page.waitForLoadState( 'load' );
	await page
		.locator( CARD )
		.getByRole( 'link', { name: 'Disconnect UnSpar' } )
		.click();
	const dialog = page.locator( 'dialog.sitechorus-dialog[open]' );
	await expect( dialog ).toContainText( 'Disconnect UnSpar?' );
	await expect( dialog ).toContainText(
		'Translations already in your site stay. Runs in progress stop. You can connect again any time.'
	);
	await expectAccessibleAdmin( page );
	await dialog.getByRole( 'button', { name: 'Disconnect' } ).click();
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'UnSpar is disconnected.'
	);
	await expect( page.locator( CARD ) ).toHaveAttribute(
		'data-sitechorus-unspar',
		'not_connected'
	);
	expect(
		onLab(
			'echo wp_json_encode( array_column( $fake->sites(), "disconnected" ) );'
		)
	).toBe( '[true]' );
} );

test( 'cancelling in UnSpar connects nothing', async ( { page } ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( SOURCES ) );
	await page
		.locator( CARD )
		.getByRole( 'button', { name: 'Connect UnSpar' } )
		.click();
	await page.getByRole( 'button', { name: 'Cancel' } ).click();
	// Straight back to the card, with no holding page in between.
	await expect( page ).toHaveURL( /tab=sources&notice=unspar_cancelled/ );
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'You cancelled in UnSpar. Nothing was connected.'
	);
	await expect( page.locator( CARD ) ).toHaveAttribute(
		'data-sitechorus-unspar',
		'not_connected'
	);
	await expectAccessibleAdmin( page );
} );

test( 'a free start under review is named on the card, and a whoami without the state shows the card as before', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await connectThroughConsent( page );
	onLab(
		'$fake->set_balance( 0 ); $fake->set_allowance_state( "under_review" );'
	);
	const card = page.locator( CARD );
	await card.getByRole( 'button', { name: 'Check again UnSpar' } ).click();
	await expect( card ).toContainText( 'Your free start is being checked.' );
	await expect(
		card.locator( '[data-sitechorus-unspar-free-start-review]' )
	).toContainText( 'buy credits to translate now' );
	await expect(
		card
			.locator( '[data-sitechorus-unspar-free-start-review]' )
			.getByRole( 'link', { name: /Buy credits/ } )
	).toBeVisible();
	await expect( card ).not.toContainText( 'Free to start' );
	await expect( card ).not.toContainText( 'no credits left' );
	await expectAccessibleAdmin( page );

	// An UnSpar that does not send the state yet: the card as it was.
	onLab(
		'$fake->set_balance( 0, 0 ); $fake->set_allowance_state( "omit" );'
	);
	await card.getByRole( 'button', { name: 'Check again UnSpar' } ).click();
	await expect( card ).toContainText(
		'Birkenhof has no UnSpar credits left.'
	);
	await expect(
		card.locator( '[data-sitechorus-unspar-free-start-review]' )
	).toHaveCount( 0 );
} );

test( 'a team key connects from the disclosure and is never shown again', async ( {
	page,
} ) => {
	const key = onLab( 'echo $fake->add_key();' ).trim();

	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( SOURCES ) );
	const card = page.locator( CARD );
	await card.getByText( 'Use a team API key instead' ).click();
	await card.getByLabel( 'Team API key' ).fill( 'usk_wrong' );
	await card.getByRole( 'button', { name: 'Save key' } ).click();
	await expect( page.locator( CARD ) ).toContainText(
		'UnSpar did not accept this key.'
	);
	await expect(
		page.locator( CARD ).getByLabel( 'Team API key' )
	).toHaveValue( '' );

	await page.locator( CARD ).getByLabel( 'Team API key' ).fill( key );
	await page
		.locator( CARD )
		.getByRole( 'button', { name: 'Save key' } )
		.click();
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'Connected to UnSpar (Birkenhof). 25 credits.'
	);
	await expect( page.locator( CARD ) ).toContainText(
		'Connected with a key'
	);
	await expect( page.locator( CARD ) ).toContainText(
		'Disconnect forgets the key here and removes this site from your UnSpar team. The key stays valid in UnSpar.'
	);
	expect( await page.content() ).not.toContain( key );
	await expectAccessibleAdmin( page );
} );

test( 'every state of the card at three widths, light and dark, with axe', async ( {
	page,
} ) => {
	const states = [
		[ 'not-connected', () => {} ],
		[
			'connected',
			async () => {
				await connectThroughConsent( page );
			},
		],
		[
			'no-credits',
			async () => {
				onLab( '$fake->set_balance( 0, 0 );' );
				await page.goto( site( 'block' ).at( SOURCES ) );
				await page
					.locator( CARD )
					.getByRole( 'button', { name: 'Check again UnSpar' } )
					.click();
				await expect( page.locator( CARD ) ).toContainText(
					'Birkenhof has no UnSpar credits left.'
				);
			},
		],
		[
			'trial-gate',
			async () => {
				onLab(
					'$fake->set_balance( 0 ); $fake->set_allowance_state( "under_review" );'
				);
				await page.goto( site( 'block' ).at( SOURCES ) );
				await page
					.locator( CARD )
					.getByRole( 'button', { name: 'Check again UnSpar' } )
					.click();
				await expect( page.locator( CARD ) ).toContainText(
					'Your free start is being checked.'
				);
				onLab( '$fake->set_allowance_state( null );' );
			},
		],
		[
			'ended',
			() => {
				onLab( '$connection->end( "expired" );' );
			},
		],
		[
			'copied-site',
			async () => {
				resetUnSpar();
				await connectThroughConsent( page );
				onLab(
					'$connection->update( array( "site_url" => "https://birkenhof-gartenbau.de" ) );'
				);
			},
		],
		[
			'auto-update-on',
			async () => {
				resetUnSpar();
				await connectThroughConsent( page );
				onLab(
					'( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::user( (int) get_user_by( "login", "admin" )->ID ), "unspar", array( "auto_update" => true ), false );'
				);
				await page.goto( site( 'block' ).at( SOURCES ) );
				await expect(
					page
						.locator( CARD )
						.getByLabel(
							'Keep translations up to date automatically'
						)
				).toBeChecked();
				await expect( page.locator( CARD ) ).toContainText(
					/Turned on by .+ on \d{1,2} \w+\./
				);
			},
		],
		[
			'not-connected-auto-update-on',
			async () => {
				onLab(
					'( new \\SiteChorus\\Sources\\UnSpar\\UnSparService() )->disconnect( \\SiteChorus\\Security\\Actor::user( (int) get_user_by( "login", "admin" )->ID ), false );'
				);
				await page.goto( site( 'block' ).at( SOURCES ) );
				await expect(
					page.locator(
						`${ CARD } [data-sitechorus-unspar-auto-update-waiting]`
					)
				).toContainText(
					'Automatic updates are on, but UnSpar is not connected. They wait until you connect again.'
				);
			},
		],
		[
			'key',
			() => {
				const key = onLab( 'echo $fake->add_key();' ).trim();
				onLab(
					`( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::system(), "unspar", array( "api_key" => "${ key }" ), false );`
				);
			},
		],
	];

	for ( const who of [ 'default', 'dark' ] ) {
		resetUnSpar();
		await page.context().clearCookies();
		await logIn( page, 'block', who );

		for ( const [ name, arrange ] of states ) {
			await arrange();

			for ( const width of WIDTHS ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.goto( site( 'block' ).at( SOURCES ) );
				await expect( page.locator( CARD ) ).toBeVisible();
				if ( who === 'dark' ) {
					await expectAccessibleCardInMidnight( page );
				} else {
					await expectAccessibleAdmin( page );
				}
				const overflow = await page.evaluate(
					() =>
						document.documentElement.scrollWidth >
						document.documentElement.clientWidth
				);
				expect( overflow, `${ name } at ${ width } px` ).toBe( false );

				if ( screenshotsWanted() ) {
					await page.locator( CARD ).scrollIntoViewIfNeeded();
					await screenshot(
						page,
						`unspar-${ name }-${ who }-${ width }`
					);
				}
			}
		}

		await page.setViewportSize( { width: 1440, height: 900 } );
	}

	await expect( page.locator( CARD ) ).toContainText(
		'Connected with a key'
	);
} );

/**
 * Approve in the fake UnSpar's consent page, but stop the browser before
 * it follows UnSpar's redirect to the callback screen: the consent form's
 * answer is fetched without following its redirect, and its address kept.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<string>} The callback address UnSpar sent back to.
 */
async function approveWithoutComingBack( page ) {
	let callback = '';
	await page.goto( site( 'block' ).at( SOURCES ) );
	await page
		.locator( CARD )
		.getByRole( 'button', { name: 'Connect UnSpar' } )
		.click();
	await expect(
		page.getByRole( 'button', { name: 'Connect site' } )
	).toBeVisible();
	await page.route( /\/fake-unspar\//, async ( route ) => {
		if ( route.request().method() !== 'POST' ) {
			await route.continue();
			return;
		}
		const response = await route.fetch( { maxRedirects: 0 } );
		callback = response.headers().location || '';
		await route.fulfill( {
			status: 200,
			contentType: 'text/html',
			body: '<p>Approved.</p>',
		} );
	} );
	await page.getByRole( 'button', { name: 'Connect site' } ).click();
	await expect.poll( () => callback ).toMatch( /sitechorus-unspar-callback/ );
	await page.unrouteAll( { behavior: 'wait' } );
	return callback;
}

/**
 * Open a callback screen and keep it: its one-second refresh back to the
 * screen the person came from is left out, so the screen can be seen.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          url  Callback address.
 */
async function openCallback( page, url ) {
	await page.route( /page=sitechorus-unspar-callback/, async ( route ) => {
		const response = await route.fetch();
		const body = ( await response.text() ).replace(
			/<meta http-equiv="refresh"[^>]*>/gi,
			''
		);
		await route.fulfill( { response, body } );
	} );
	await page.goto( url );
	await page.unrouteAll( { behavior: 'wait' } );
}

test( 'the card on a site without HTTPS against the production UnSpar offers the key, at three widths', async ( {
	page,
} ) => {
	// A mu-plugin that loads before the lab's fake points SiteChorus at the
	// production address; loading the card contacts nobody, and the lab
	// blocks every outside request anyway.
	const PRODUCTION =
		'WPMU_PLUGIN_DIR . "/0-sitechorus-lab-production-unspar.php"';
	labWp( 'block', [
		'eval',
		`file_put_contents( ${ PRODUCTION }, "<?php define( 'SITECHORUS_UNSPAR_URL', 'https://app.unspar.com' );\\n" );`,
	] );

	try {
		for ( const who of [ 'default', 'dark' ] ) {
			await page.context().clearCookies();
			await logIn( page, 'block', who );

			for ( const width of WIDTHS ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.goto( site( 'block' ).at( SOURCES ) );
				await expect(
					page
						.locator( CARD )
						.locator( '[data-sitechorus-unspar-https]' )
				).toHaveText(
					'The one-click connection needs HTTPS. Paste a team API key instead.'
				);
				await expect(
					page.locator( CARD ).getByLabel( 'Team API key' )
				).toBeVisible();
				if ( screenshotsWanted() ) {
					await page.locator( CARD ).scrollIntoViewIfNeeded();
					await screenshot(
						page,
						`unspar-https-missing-${ who }-${ width }`
					);
				}
			}
		}
	} finally {
		labWp( 'block', [ 'eval', `unlink( ${ PRODUCTION } );` ] );
		await page.setViewportSize( { width: 1440, height: 900 } );
	}
} );

test( 'the card on a site whose admin is on another host offers only the key, at three widths, light and dark, with axe', async ( {
	page,
} ) => {
	// The address state reads the site's own settings and contacts nobody, so
	// moving the site address for the shot is enough. It moves the lab's fake
	// UnSpar too (it lives at home_url( '/fake-unspar' )), which nothing here calls.
	const home = labWp( 'block', [ 'option', 'get', 'home' ] ).trim();
	labWp( 'block', [
		'option',
		'update',
		'home',
		'http://www.birkenhof-gartenbau.test',
	] );

	try {
		for ( const who of [ 'default', 'dark' ] ) {
			await page.context().clearCookies();
			await logIn( page, 'block', who );

			for ( const width of WIDTHS ) {
				await page.setViewportSize( { width, height: 900 } );
				await page.goto( site( 'block' ).at( SOURCES ) );
				const card = page.locator( CARD );
				await expect(
					card.locator( '[data-sitechorus-unspar-address]' )
				).toHaveText(
					/^The one-click connection needs the site and its admin on one address\. This site is at www\.birkenhof-gartenbau\.test, but its admin is at .+\. Paste a team API key instead\.$/
				);
				await expect( card.getByLabel( 'Team API key' ) ).toBeVisible();
				await expect(
					card.getByRole( 'button', { name: 'Connect UnSpar' } )
				).toHaveCount( 0 );
				if ( who === 'dark' ) {
					await expectAccessibleCardInMidnight( page );
				} else {
					await expectAccessibleAdmin( page );
				}
				if ( screenshotsWanted() ) {
					await card.scrollIntoViewIfNeeded();
					await screenshot(
						page,
						`unspar-address-mismatch-${ who }-${ width }`
					);
				}
			}
		}
	} finally {
		labWp( 'block', [ 'option', 'update', 'home', home ] );
		await page.setViewportSize( { width: 1440, height: 900 } );
	}
} );

test( 'every callback screen at three widths, light and dark', async ( {
	page,
} ) => {
	const CALLBACK = '/wp-admin/admin.php?page=sitechorus-unspar-callback';
	// Each state brings the callback screen up afresh, and says what it shows.
	const states = [
		[
			'callback-connected',
			async () => {
				await openCallback(
					page,
					await approveWithoutComingBack( page )
				);
				return 'Connected to UnSpar (Birkenhof).';
			},
		],
		[
			'callback-cancelled',
			async () => {
				await page.goto( site( 'block' ).at( SOURCES ) );
				await page
					.locator( CARD )
					.getByRole( 'button', { name: 'Connect UnSpar' } )
					.click();
				await page.getByRole( 'button', { name: 'Cancel' } ).click();
				return 'You cancelled in UnSpar. Nothing was connected.';
			},
		],
		[
			'callback-expired',
			async () => {
				await openCallback(
					page,
					site( 'block' ).at(
						`${ CALLBACK }&code=old&state=no-such-approval`
					)
				);
				return 'This approval has expired.';
			},
		],
		[
			'callback-other-site',
			async () => {
				const callback = await approveWithoutComingBack( page );
				// UnSpar answers that the approval is bound to another site.
				labWp( 'block', [
					'option',
					'update',
					'sitechorus_lab_fake_unspar_script',
					JSON.stringify( [
						{ match: '#^/api/v1/connected-sites$#', with: 409 },
					] ),
					'--format=json',
				] );
				await openCallback( page, callback );
				return 'This UnSpar approval belongs to another site. Connect again from here.';
			},
		],
		[
			'callback-purchase',
			async () => {
				const key = onLab( 'echo $fake->add_key();' ).trim();
				onLab(
					`( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::system(), "unspar", array( "api_key" => "${ key }" ), false );`
				);
				// A Translate dialog of this person waits for the purchase.
				onLab(
					'foreach ( get_users( array( "role" => "administrator", "fields" => "ID" ) ) as $id ) { \\SiteChorus\\Sources\\UnSpar\\UnSparService::note_purchase_wait( (int) $id ); }'
				);
				await openCallback(
					page,
					site( 'block' ).at( `${ CALLBACK }&purchase=1` )
				);
				return 'Birkenhof has 25 UnSpar credits.';
			},
		],
		[
			'callback-purchase-by-hand',
			async () => {
				const key = onLab( 'echo $fake->add_key();' ).trim();
				onLab(
					`( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::system(), "unspar", array( "api_key" => "${ key }" ), false );`
				);
				// No credits on the team and no dialog waiting: opened by hand.
				onLab(
					'$fake->set_balance( 0 ); delete_transient( \\SiteChorus\\Sources\\UnSpar\\UnSparService::BALANCE_TRANSIENT ); foreach ( get_users( array( "role" => "administrator", "fields" => "ID" ) ) as $id ) { delete_transient( \\SiteChorus\\Sources\\UnSpar\\UnSparService::PURCHASE_WAIT_PREFIX . $id ); }'
				);
				await openCallback(
					page,
					site( 'block' ).at( `${ CALLBACK }&purchase=1` )
				);
				await expect(
					page.getByRole( 'link', {
						name: 'Settings → Translation sources',
					} )
				).toBeVisible();
				return 'Nothing is waiting here.';
			},
		],
	];

	for ( const who of [ 'default', 'dark' ] ) {
		await page.context().clearCookies();
		await logIn( page, 'block', who );

		for ( const [ name, arrange ] of states ) {
			for ( const width of WIDTHS ) {
				resetUnSpar();
				await page.setViewportSize( { width, height: 900 } );
				const sentence = await arrange();
				await expect( page.locator( '.wrap' ).first() ).toContainText(
					sentence
				);
				if ( screenshotsWanted() ) {
					await screenshot(
						page,
						`unspar-${ name }-${ who }-${ width }`
					);
				}
			}
		}
	}

	await page.setViewportSize( { width: 1440, height: 900 } );
	resetUnSpar();
} );

test( 'connecting and disconnecting work without JavaScript @no-js', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await connectThroughConsent( page );
	await expect( page.locator( CARD ) ).toHaveAttribute(
		'data-sitechorus-unspar',
		'connected'
	);

	await page
		.locator( CARD )
		.getByRole( 'link', { name: 'Disconnect UnSpar' } )
		.click();
	await expect( page ).toHaveURL( /view=disconnect-unspar/ );
	await expectOnePrimary( page );
	await page.getByRole( 'button', { name: 'Disconnect' } ).click();
	await expect( page.locator( '.sitechorus-notice' ) ).toContainText(
		'UnSpar is disconnected.'
	);
	await expect( page.locator( CARD ) ).toHaveAttribute(
		'data-sitechorus-unspar',
		'not_connected'
	);
} );
