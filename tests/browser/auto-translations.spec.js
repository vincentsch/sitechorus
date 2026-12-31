/**
 * The automatic translation of new pages and posts on the block lab, with
 * WordPress AI backed by the tests' fake AI client, into the lab's hidden
 * French:
 *
 * - the card "New pages and posts" on French's page: turned on with the
 *   mouse, "Turned on by … on …", the line about a missing monthly cap and
 *   its "Set a cap", and turned off again with the keyboard;
 * - the Translate dialog's "Then" section: "Also translate new pages and
 *   posts automatically", ticked, starts the run and turns the setting on;
 *   afterwards the dialog shows French's sentence instead;
 * - the same on the Translate page without JavaScript (`@no-js`);
 * - the two "Needs attention" rows, a blocked and a stopped automatic
 *   translation, with "Translate it" for its one post and "Edit French";
 * - screenshots of the card (off, on without a cap, on), the dialog's
 *   "Then" section with the checkbox and with the line, and both rows, at
 *   390, 768 and 1440 px, light and dark, when wanted.
 *
 * Every test leaves French with the setting off and nothing queued, so the
 * other specs' posts are never translated by themselves.
 */
const { test, expect: baseExpect } = require( '@playwright/test' );
const {
	WIDTHS,
	clearAttention,
	editorScenario,
	expectAccessibleAdmin,
	holdRuns,
	labWp,
	logIn,
	runQueue,
	screenshot,
	screenshotsWanted,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 480_000, mode: 'serial' } );

const expect = baseExpect.configure( { timeout: 30_000 } );

const FRENCH =
	'/wp-admin/admin.php?page=sitechorus-languages&view=edit&edition=fr';
const MISSING_IN_FRENCH =
	'/wp-admin/admin.php?page=sitechorus-translations&edition=fr&status=missing&type=post%3Apost';

/**
 * Run PHP on the block lab; `$admin` is the lab's administrator as an actor.
 *
 * @param {string} php Code.
 * @return {string} What it printed.
 */
function onLab( php ) {
	return labWp( 'block', [
		'eval',
		`$admin = \\SiteChorus\\Security\\Actor::user( (int) get_user_by( "login", "admin" )->ID ); ${ php }`,
	] ).trim();
}

/**
 * French's source for new pages and posts, empty when it has none.
 *
 * @return {string} Source ID.
 */
function frenchSource() {
	return onLab(
		'echo ( new \\SiteChorus\\Editions\\EditionRegistry() )->get( "fr" )->auto_translate_new["source"] ?? "";'
	);
}

/**
 * French without automatic translation, nothing queued or waiting, its rows
 * gone and WordPress AI without a monthly cap.
 */
function reset() {
	onLab(
		'( new \\SiteChorus\\Editions\\EditionService() )->update( \\SiteChorus\\Security\\Actor::system(), "fr", array( "auto_translate_new" => null ) ); delete_option( "sitechorus_auto_translations" ); as_unschedule_all_actions( "sitechorus_auto_translate_new" ); ( new \\SiteChorus\\Jobs\\AutoUpdateProblems() )->clear( "auto_translate", null, "fr" ); ( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::system(), "wordpress-ai", array( "monthly_cap" => null ), false );'
	);
}

/**
 * The card "New pages and posts".
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {import('@playwright/test').Locator} The card.
 */
function card( page ) {
	return page.locator(
		'section[aria-labelledby="sitechorus-new-posts-title"]'
	);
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

/**
 * Open the Translate dialog for one post missing in French, from the
 * Translations list found by its title, and wait for its estimate.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          post  Post ID.
 * @param {string}                          title Its title.
 */
async function openDialogFor( page, post, title ) {
	await page.goto(
		site( 'block' ).at(
			`${ MISSING_IN_FRENCH }&search=${ encodeURIComponent( title ) }`
		)
	);
	await page.locator( `#sitechorus-row-post-${ post }` ).check();
	await page.locator( '#sitechorus-bulk' ).selectOption( 'translate' );
	await page
		.locator( '[data-sitechorus-bulk-bar]' )
		.getByRole( 'button', { name: 'Apply' } )
		.click();
	await expect( dialog( page ) ).toBeVisible();
	// WordPress AI, whatever source the person used last in another spec.
	const ai = dialog( page ).locator( 'input[value="wordpress-ai"]' );
	await expect( ai ).toBeEnabled( { timeout: 20_000 } );
	await ai.check();
	await expect(
		dialog( page ).getByRole( 'button', {
			name: /^Translate 1 (post|page)$/,
		} )
	).toBeEnabled( { timeout: 20_000 } );
}

test.beforeAll( () => {
	holdRuns( 'block', true );
	// UnSpar not connected, whatever an earlier spec left: its card is shown disabled.
	onLab( 'delete_option( "sitechorus_unspar" );' );
	reset();
} );

test.afterAll( () => {
	reset();
	holdRuns( 'block', false );
} );

test( "French's page turns the automatic translation of new pages and posts on and off", async ( {
	page,
} ) => {
	for ( const who of [ 'default', 'dark' ] ) {
		await page.context().clearCookies();
		await logIn( page, 'block', who );

		for ( const width of WIDTHS ) {
			reset();
			await page.setViewportSize( { width, height: 900 } );
			await page.goto( site( 'block' ).at( FRENCH ) );

			await expect( card( page ) ).toContainText(
				'New pages and posts in English are not translated into French automatically.'
			);
			await expect(
				card( page ).getByLabel( /^Not automatically/ )
			).toBeChecked();
			await expect(
				card( page ).getByLabel( /^Automatically with UnSpar/ )
			).toBeDisabled();
			await expect( card( page ) ).toContainText(
				'French is hidden, so only you see the translations.'
			);
			if ( who === 'default' && width === 1440 ) {
				await expectAccessibleAdmin( page );
			}
			if ( screenshotsWanted() ) {
				await card( page ).scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`auto-translate-card-off-${ who }-${ width }`
				);
			}

			// Turned on with the mouse: who and when, and the missing cap.
			await card( page )
				.getByLabel( /^Automatically with WordPress AI/ )
				.check();
			await page
				.locator( 'button[type="submit"]:visible', { hasText: 'Save' } )
				.first()
				.click();
			await expect(
				page.locator( '.notice-success.sitechorus-notice' )
			).toContainText( 'Saved French.' );
			expect( frenchSource() ).toBe( 'wordpress-ai' );

			await page.goto( site( 'block' ).at( FRENCH ) );
			await expect(
				card( page ).locator( '[data-sitechorus-auto-translate-new]' )
			).toHaveText(
				/^New pages and posts in English are translated into French with WordPress AI a few minutes after they are published\. Turned on by .+ on \d{1,2} \w+\.$/
			);
			await expect( card( page ) ).toContainText(
				'No monthly cap is set for WordPress AI.'
			);
			await expect(
				card( page ).getByRole( 'link', { name: /^Set a cap/ } )
			).toHaveAttribute( 'href', /tab=sources/ );
			await expect(
				card( page ).locator(
					'[data-sitechorus-auto-translate-updates]'
				)
			).toContainText(
				'turn on automatic updates for WordPress AI in Translation sources.'
			);
			if ( who === 'default' && width === 1440 ) {
				await expectAccessibleAdmin( page );
			}
			if ( screenshotsWanted() ) {
				await card( page ).scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`auto-translate-card-on-without-cap-${ who }-${ width }`
				);
			}

			// With a cap, the line about it goes.
			onLab(
				'( new \\SiteChorus\\Sources\\SourceService() )->update( $admin, "wordpress-ai", array( "monthly_cap" => 100000 ), false );'
			);
			await page.goto( site( 'block' ).at( FRENCH ) );
			await expect( card( page ) ).not.toContainText(
				'No monthly cap is set'
			);
			if ( screenshotsWanted() ) {
				await card( page ).scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`auto-translate-card-on-${ who }-${ width }`
				);
			}
		}
	}

	// Turned off with the keyboard only.
	await page.setViewportSize( { width: 1440, height: 900 } );
	await page.goto( site( 'block' ).at( FRENCH ) );
	const off = card( page ).getByLabel( /^Not automatically/ );
	await tabTo(
		page,
		card( page ).getByLabel( /^Automatically with WordPress AI/ ),
		200
	);
	await page.keyboard.press( 'ArrowUp' );
	await expect( off ).toBeChecked();
	// The change brings up the "Unsaved changes" bar, the last part of the page, with the page's Save.
	await tabTo(
		page,
		page.locator( '[data-sitechorus-unsaved] button' ),
		200
	);
	await page.keyboard.press( 'Enter' );
	await expect(
		page.locator( '.notice-success.sitechorus-notice' )
	).toContainText( 'Saved French.' );
	expect( frenchSource() ).toBe( '' );
} );

test( 'the Translate dialog turns it on with the run, and then says so', async ( {
	page,
} ) => {
	reset();
	const first = editorScenario(
		'block',
		'post',
		'en',
		'Pruning apple trees'
	);
	const second = editorScenario( 'block', 'post', 'en', 'Storing apples' );

	for ( const who of [ 'default', 'dark' ] ) {
		await page.context().clearCookies();
		await logIn( page, 'block', who );

		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await openDialogFor( page, first, 'Pruning apple trees' );
			const box = dialog( page ).getByLabel(
				'Also translate new pages and posts automatically'
			);
			await expect( box ).not.toBeChecked();
			await expect(
				dialog( page ).locator( '.sc-translate-then' )
			).toContainText(
				'From now on, new pages and posts in English are translated into French with WordPress AI a few minutes after they are published. Their translations are published like their originals.'
			);
			if ( who === 'default' && width === 1440 ) {
				await expectAccessibleAdmin( page );
			}
			if ( screenshotsWanted() ) {
				await dialog( page )
					.locator( '.sc-translate-then' )
					.scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`auto-translate-dialog-checkbox-${ who }-${ width }`
				);
			}
			await dialog( page )
				.getByRole( 'button', { name: 'Cancel' } )
				.click();
		}
	}

	// Ticked, the run starts and French translates new pages and posts from then on.
	await page.setViewportSize( { width: 1440, height: 900 } );
	await openDialogFor( page, first, 'Pruning apple trees' );
	await dialog( page )
		.getByLabel( 'Also translate new pages and posts automatically' )
		.check();
	await dialog( page )
		.getByRole( 'button', { name: /^Translate 1 (post|page)$/ } )
		.click();
	await expect( dialog( page ) ).toContainText(
		/Translating 1 (post|page)( and \d+ images?)? into French\./
	);
	await expect.poll( () => frenchSource() ).toBe( 'wordpress-ai' );
	await expect(
		dialog( page ).locator( '[data-sitechorus-auto-translate-refusal]' )
	).toHaveCount( 0 );
	runQueue( 'block' );
	await dialog( page )
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: /^(Close|Run in the background)$/ } )
		.first()
		.click();

	// The next dialog says what happens with new posts instead.
	for ( const who of [ 'default', 'dark' ] ) {
		await page.context().clearCookies();
		await logIn( page, 'block', who );

		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await openDialogFor( page, second, 'Storing apples' );
			await expect(
				dialog( page ).locator(
					'[data-sitechorus-auto-translate-line]'
				)
			).toHaveText(
				'New pages and posts in English are translated into French with WordPress AI a few minutes after they are published.'
			);
			await expect(
				dialog( page ).getByLabel(
					'Also translate new pages and posts automatically'
				)
			).toHaveCount( 0 );
			if ( screenshotsWanted() ) {
				await dialog( page )
					.locator( '.sc-translate-then' )
					.scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`auto-translate-dialog-line-${ who }-${ width }`
				);
			}
			await dialog( page )
				.getByRole( 'button', { name: 'Cancel' } )
				.click();
		}
	}

	reset();
} );

test( 'the Translate page without JavaScript turns it on with the run @no-js', async ( {
	page,
} ) => {
	reset();
	const post = editorScenario( 'block', 'post', 'en', 'Grafting pears' );

	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at(
			`/wp-admin/admin.php?page=sitechorus-translations&view=translate&objects=post%3A${ post }&editions=fr&source=wordpress-ai`
		)
	);
	const box = page.getByLabel(
		'Also translate new pages and posts automatically'
	);
	await expect( box ).not.toBeChecked();
	await expect( page.locator( '.sc-translate-then' ) ).toContainText(
		'These runs start without asking you to confirm the estimate, and count against the monthly cap.'
	);
	await box.check();
	await Promise.all( [
		page.waitForURL( /page=sitechorus-jobs&job=.*notice=started/ ),
		page
			.getByRole( 'button', { name: /^Translate 1 (post|page)$/ } )
			.click(),
	] );
	await expect( page.locator( '.notice-success' ) ).toContainText(
		'The run started.'
	);
	await expect( page.locator( '.notice-warning' ) ).toHaveCount( 0 );
	expect( frenchSource() ).toBe( 'wordpress-ai' );

	reset();
} );

test( 'Needs attention says when an automatic translation could not run or stopped', async ( {
	page,
} ) => {
	reset();
	clearAttention( 'block' );
	const post = editorScenario( 'block', 'post', 'en', 'Planting hedges' );
	onLab(
		`$problems = new \\SiteChorus\\Jobs\\AutoUpdateProblems(); $problems->translation_blocked( "wordpress-ai", "fr", array( ${ post } ), \\SiteChorus\\Jobs\\AutoUpdateProblems::CAUSE_CAP, "", array( "cap" => 5000 ) ); $problems->translation_stopped( "fr", "wordpress-ai", \\SiteChorus\\Jobs\\AutoTranslations::stopped_sentence( "French", "Kim Berger" ) );`
	);

	// As the lab's translator: people who manage SiteChorus see the setup checklist there while a language is hidden.
	const translator = site( 'block' ).seed.translator.login;
	for ( const scheme of [ 'fresh', 'midnight' ] ) {
		labWp( 'block', [
			'user',
			'meta',
			'update',
			translator,
			'admin_color',
			scheme,
		] );
		await page.context().clearCookies();
		await logIn( page, 'block', 'translator' );

		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await page.goto(
				site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus' )
			);
			const attention = page.locator(
				'section[aria-labelledby="sitechorus-attention-title"]'
			);
			await expect( attention ).toContainText(
				'1 new post was not translated into French automatically. The run would have gone over the monthly cap of 5,000 words for WordPress AI.'
			);
			await expect( attention ).toContainText(
				"Automatic translation into French stopped because Kim Berger can no longer start translation runs. Turn it on again on the language's page."
			);
			await expect(
				attention.getByRole( 'link', { name: /^Translate it/ } )
			).toBeVisible();
			await expect(
				attention.getByRole( 'link', { name: /^Edit French/ } )
			).toBeVisible();
			if ( scheme === 'fresh' ) {
				await expectAccessibleAdmin( page );
			}
			if ( screenshotsWanted() ) {
				await attention.scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`auto-translate-attention-${
						scheme === 'fresh' ? 'default' : 'dark'
					}-${ width }`
				);
			}
		}
	}
	labWp( 'block', [
		'user',
		'meta',
		'update',
		translator,
		'admin_color',
		'fresh',
	] );

	// "Translate it" opens the Translate dialog with that post and French.
	await page.setViewportSize( { width: 1440, height: 900 } );
	await page.goto(
		site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus' )
	);
	await page
		.locator( 'section[aria-labelledby="sitechorus-attention-title"]' )
		.getByRole( 'link', { name: /^Translate it/ } )
		.click();
	await expect( dialog( page ) ).toContainText( 'French' );

	reset();
} );
