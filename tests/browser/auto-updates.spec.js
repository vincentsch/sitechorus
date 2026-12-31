/**
 * Automatic updates on the block lab, with WordPress AI backed by the
 * tests' fake AI client and UnSpar answered by the fake UnSpar inside the
 * lab:
 *
 * - "Keep translations up to date automatically" on the WordPress AI card,
 *   turned on and off with the tab's Save, with "Turned on by … on …";
 * - the block editor's pre-publish check: "English updates itself with
 *   WordPress AI and publishes" only while automatic updates are on,
 *   otherwise "Update German afterwards with "Update…"";
 * - a translation queued for an automatic update: "Updates by itself in a
 *   few minutes" with "Update now…" in the block editor panel, then the
 *   run's Activity lines ("Automatic update of … (turned on by …)" and one
 *   line for German that links the run);
 * - an automatic run on the Jobs screen ("Automatic update of …", "Started
 *   automatically … (turned on by …)");
 * - the "Needs attention" rows of an automatic update UnSpar could not run
 *   (its team key connection ended) and of automatic updates that stopped (the
 *   person may no longer start runs), with "Update it" for its one post;
 * - screenshots of the panel row, the Activity lines, the WordPress AI and
 *   the UnSpar card with automatic updates on, the Job screen of an
 *   automatic run and the attention rows at 390, 768 and 1440 px, light and
 *   dark, when wanted.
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
	quietBlockEditor,
	runQueue,
	screenshot,
	screenshotsWanted,
	site,
} = require( './support' );

test.describe.configure( { timeout: 480_000, mode: 'serial' } );

const expect = baseExpect.configure( { timeout: 30_000 } );

const SOURCES = '/wp-admin/admin.php?page=sitechorus-settings&tab=sources';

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
 * Translate a post into German with a source, as the admin, and work the
 * queue until the translation exists (UnSpar's polls come a second apart).
 *
 * @param {string} post   Post ID.
 * @param {string} source Source ID.
 */
function translate( post, source ) {
	onLab(
		`$jobs = new \\SiteChorus\\Jobs\\JobService(); $request = new \\SiteChorus\\Jobs\\RunRequest( \\SiteChorus\\Jobs\\Selection::ids( array( ${ post } ) ), array( "de" ), "${ source }" ); $estimate = $jobs->estimate( $admin, $request ); $jobs->start( $admin, new \\SiteChorus\\Jobs\\RunRequest( \\SiteChorus\\Jobs\\Selection::ids( array( ${ post } ) ), array( "de" ), "${ source }", null, $estimate["id"] ), false );`
	);
	for ( let round = 0; round < 20; round++ ) {
		runQueue( 'block' );
		const done = onLab(
			`$member = ( new \\SiteChorus\\Sync\\Sync() )->member_for( ${ post }, "de" ); echo null === $member ? "no" : "yes";`
		);
		if ( done === 'yes' ) {
			return;
		}
	}
	throw new Error( `Post ${ post } was not translated with ${ source }.` );
}

/**
 * Turn automatic updates of a source on or off, as the admin.
 *
 * @param {string}  source Source ID.
 * @param {boolean} on     On or off.
 */
function autoUpdates( source, on ) {
	onLab(
		`( new \\SiteChorus\\Sources\\SourceService() )->update( $admin, "${ source }", array( "auto_update" => ${
			on ? 'true' : 'false'
		} ), false );`
	);
}

/**
 * Change the original's paragraph, as a person saving it would.
 *
 * @param {string} post Post ID.
 * @param {string} text Text to add.
 */
function changeOriginal( post, text ) {
	onLab(
		`$post = get_post( ${ post } ); wp_update_post( array( "ID" => ${ post }, "post_content" => str_replace( ".</p>", " ${ text }.</p>", $post->post_content ) ) );`
	);
}

/**
 * Forget the fake UnSpar, its connection, automatic updates and their problems.
 */
function reset() {
	onLab(
		'delete_option( "sitechorus_unspar" ); delete_option( "sitechorus_lab_fake_unspar" ); delete_option( "sitechorus_lab_fake_unspar_speed" ); delete_option( "sitechorus_auto_updates" ); delete_option( "sitechorus_auto_update_problems" ); foreach ( array( "wordpress-ai", "unspar" ) as $id ) { ( new \\SiteChorus\\Sources\\SourceService() )->update( \\SiteChorus\\Security\\Actor::system(), $id, array( "auto_update" => false ), false ); } as_unschedule_all_actions( "sitechorus_auto_update" );'
	);
}

test.beforeAll( () => {
	holdRuns( 'block', true );
	quietBlockEditor( 'block' );
	reset();
} );

test.afterAll( () => {
	reset();
	holdRuns( 'block', false );
} );

test( 'the WordPress AI card turns automatic updates on and off with Save', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( SOURCES ) );

	const card = page.locator( '[data-sitechorus-auto-update="wordpress-ai"]' );
	const box = card.getByLabel( 'Keep translations up to date automatically' );
	await expect( box ).not.toBeChecked();
	await expect( card ).toContainText(
		'Each language decides under When a translation is updated'
	);
	await expect(
		page.locator( '[data-sitechorus-auto-update="manual"]' )
	).toHaveCount( 0 );

	await box.check();
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( page.locator( '.sitechorus-notice' ) ).toBeVisible();
	await expect( box ).toBeChecked();
	await expect(
		card.locator( '[data-sitechorus-auto-update-since]' )
	).toHaveText( /^Turned on by .+ on \d{1,2} \w+\.$/ );
	await expectAccessibleAdmin( page );

	await box.uncheck();
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( page.locator( '.sitechorus-notice' ) ).toBeVisible();
	await expect( box ).not.toBeChecked();
	await expect(
		card.locator( '[data-sitechorus-auto-update-since]' )
	).toHaveCount( 0 );
} );

test( 'the pre-publish check says a language updates itself only while automatic updates are on', async ( {
	page,
} ) => {
	const post = editorScenario( 'block', 'post', 'en', 'Mulching the beds' );
	translate( post, 'wordpress-ai' );
	// The original goes back to draft, so publishing it shows the pre-publish check.
	onLab(
		`wp_update_post( array( "ID" => ${ post }, "post_status" => "draft" ) );`
	);

	const check = async () => {
		await page.goto(
			site( 'block' ).at(
				`/wp-admin/post.php?post=${ post }&action=edit`
			)
		);
		await page
			.getByRole( 'button', { name: 'Publish', exact: true } )
			.first()
			.click();
		const panel = page.locator( '.sitechorus-editor-panel__prepublish' );
		await expect( panel ).toBeVisible( { timeout: 60_000 } );
		return panel;
	};

	await logIn( page, 'block' );
	let panel = await check();
	await expect( panel ).toContainText(
		'Update German afterwards with "Update…" in the Translations panel.'
	);
	await expect( panel ).not.toContainText( 'updates itself' );

	autoUpdates( 'wordpress-ai', true );
	panel = await check();
	await expect( panel ).toContainText(
		'German updates itself with WordPress AI and publishes'
	);

	autoUpdates( 'wordpress-ai', false );
	onLab(
		`wp_update_post( array( "ID" => ${ post }, "post_status" => "publish" ) );`
	);
} );

test( 'a queued automatic update reads "Updates by itself" in the editor and SiteChorus in Activity', async ( {
	page,
} ) => {
	const post = editorScenario( 'block', 'post', 'en', 'Pricking out' );
	translate( post, 'wordpress-ai' );
	autoUpdates( 'wordpress-ai', true );
	changeOriginal( post, 'Use a pencil' );

	// The save queued the German translation; nothing runs before the delay.
	expect(
		onLab(
			`echo wp_json_encode( ( new \\SiteChorus\\Jobs\\AutoUpdateQueue() )->all()["wordpress-ai"]["de"] ?? array() );`
		)
	).toContain( `"${ post }"` );

	// The editor's sidebar is open on wide screens only, so the row is shot at 1440 px.
	for ( const who of [ 'default', 'dark' ] ) {
		await page.context().clearCookies();
		await logIn( page, 'block', who );

		for ( const width of [ 1440 ] ) {
			// The other account's visit left WordPress's edit lock behind.
			onLab( `delete_post_meta( ${ post }, "_edit_lock" );` );
			await page.setViewportSize( { width, height: 900 } );
			await page.goto(
				site( 'block' ).at(
					`/wp-admin/post.php?post=${ post }&action=edit`
				)
			);
			const row = page.locator(
				'.components-panel__body.sitechorus-editor-panel .sitechorus-editor-panel__row[data-edition="de"]'
			);
			await expect( row ).toBeVisible( { timeout: 60_000 } );
			await expect( row ).toContainText( /Outdated/ );
			await expect(
				row.locator( '[data-sitechorus-auto-update-queued]' )
			).toHaveText( 'Updates by itself in a few minutes' );
			await expect(
				row.getByRole( 'button', { name: /^Update now…/ } )
			).toBeVisible();
			if ( screenshotsWanted() ) {
				await row.scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`auto-update-panel-row-${ who }-${ width }`
				);
			}
		}
	}

	// The update runs, and Activity names SiteChorus for the person, with one line for German.
	const job = onLab(
		'echo ( new \\SiteChorus\\Jobs\\AutoUpdates() )->run( "wordpress-ai", "de" );'
	);
	expect( job ).toMatch( /^[0-9A-Z]{26}$/ );
	runQueue( 'block' );

	for ( const who of [ 'default', 'dark' ] ) {
		await page.context().clearCookies();
		await logIn( page, 'block', who );

		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );
			await page.goto(
				site( 'block' ).at(
					'/wp-admin/admin.php?page=sitechorus-activity&kind=runs'
				)
			);
			const started = page.locator( '.sc-activity-entry', {
				hasText: 'Automatic update of "Pricking out"',
			} );
			await expect( started.first() ).toContainText(
				/Automatic update of "Pricking out" in German with WordPress AI \(turned on by .+\)\./
			);
			const finished = page.locator( '.sc-activity-entry', {
				hasText: 'WordPress AI updated "Pricking out" in German.',
			} );
			await expect( finished ).toHaveCount( 1 );
			await expect(
				finished.getByRole( 'link', { name: 'Open the run' } )
			).toHaveAttribute( 'href', new RegExp( `job=${ job }` ) );
			if ( who === 'default' ) {
				await expectAccessibleAdmin( page );
			}
			if ( screenshotsWanted() ) {
				await screenshot(
					page,
					`auto-update-activity-${ who }-${ width }`
				);
			}

			// The WordPress AI card with automatic updates on.
			await page.goto( site( 'block' ).at( SOURCES ) );
			const card = page.locator(
				'[data-sitechorus-auto-update="wordpress-ai"]'
			);
			await expect(
				card.getByLabel( 'Keep translations up to date automatically' )
			).toBeChecked();
			if ( screenshotsWanted() ) {
				await card.scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`auto-update-card-on-${ who }-${ width }`
				);
			}
		}
	}

	autoUpdates( 'wordpress-ai', false );
} );

test( 'an automatic run on the Jobs screen and the attention rows', async ( {
	page,
} ) => {
	clearAttention( 'block' );

	// An automatic update with WordPress AI.
	const post = editorScenario( 'block', 'post', 'en', 'Saving seeds' );
	translate( post, 'wordpress-ai' );
	autoUpdates( 'wordpress-ai', true );
	changeOriginal( post, 'Dry them first' );
	const job = onLab(
		'echo ( new \\SiteChorus\\Jobs\\AutoUpdates() )->run( "wordpress-ai", "de" );'
	);
	expect( job ).toMatch( /^[0-9A-Z]{26}$/ );
	runQueue( 'block' );

	// UnSpar's automatic update after the connection ended.
	const unsparPost = editorScenario( 'block', 'post', 'en', 'Herb spiral' );
	labWp( 'block', [
		'option',
		'update',
		'sitechorus_lab_fake_unspar_speed',
		JSON.stringify( { batch_seconds: 0 } ),
	] );
	onLab(
		'( new \\SiteChorus\\Sources\\UnSpar\\UnSparService() )->connect_with_key( $admin, sitechorus_lab_fake_unspar()->add_key(), false );'
	);
	translate( unsparPost, 'unspar' );
	autoUpdates( 'unspar', true );
	changeOriginal( unsparPost, 'Use stones from the garden' );
	onLab(
		'( new \\SiteChorus\\Sources\\UnSpar\\Connection() )->end( "expired" ); ( new \\SiteChorus\\Jobs\\AutoUpdates() )->run( "unspar", "de" );'
	);

	// WordPress AI's automatic updates stop: the person they ran for may no longer translate.
	onLab(
		`$user = get_user_by( "login", "auto-update-gone" ) ?: get_user_by( "id", wp_create_user( "auto-update-gone", wp_generate_password(), "auto-update-gone@example.invalid" ) ); wp_update_user( array( "ID" => $user->ID, "display_name" => "Kim Berger" ) ); $store = new \\SiteChorus\\Settings\\SettingsStore(); $store->save( $store->get()->with_auto_update( "wordpress-ai", array( "on" => true, "by" => (int) $user->ID, "since" => gmdate( "Y-m-d\\\\TH:i:s\\\\Z" ) ) ) ); $post = get_post( ${ post } ); wp_update_post( array( "ID" => ${ post }, "post_content" => str_replace( "Dry them first", "Dry them well", $post->post_content ) ) ); ( new \\SiteChorus\\Jobs\\AutoUpdates() )->run( "wordpress-ai", "de" );`
	);

	for ( const who of [ 'default', 'dark' ] ) {
		await page.context().clearCookies();
		await logIn( page, 'block', who );

		for ( const width of WIDTHS ) {
			await page.setViewportSize( { width, height: 900 } );

			await page.goto(
				site( 'block' ).at(
					`/wp-admin/admin.php?page=sitechorus-jobs&job=${ job }`
				)
			);
			await expect( page.locator( 'h1' ) ).toContainText(
				'Automatic update of "Saving seeds" in German with WordPress AI'
			);
			await expect( page.locator( '.wrap' ) ).toContainText(
				/Started automatically \(turned on by .+\)\./
			);
			if ( who === 'default' ) {
				await expectAccessibleAdmin( page );
			}
			if ( screenshotsWanted() ) {
				await screenshot( page, `auto-update-job-${ who }-${ width }` );
			}

			// The UnSpar card with automatic updates on, while the connection ended.
			await page.goto( site( 'block' ).at( SOURCES ) );
			const card = page.locator( 'section.sc-unspar' );
			await expect(
				card.getByLabel( 'Keep translations up to date automatically' )
			).toBeChecked();
			if ( screenshotsWanted() ) {
				await card.scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`unspar-auto-update-on-ended-${ who }-${ width }`
				);
			}
		}
	}

	// "Needs attention", as the lab's translator sees it: people who manage
	// SiteChorus see the setup checklist there while a language is hidden.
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
				'1 post in German was not updated automatically. UnSpar no longer accepts the saved key.'
			);
			await expect( attention ).toContainText(
				'Automatic updates with WordPress AI stopped because Kim Berger can no longer start translation runs. Turn them on again in Translation sources.'
			);
			await expect(
				attention.getByRole( 'link', { name: /^Connect again/ } )
			).toBeVisible();
			// Of the UnSpar row, and of the post WordPress AI's stop left outdated.
			await expect(
				attention.getByRole( 'link', { name: /^Update it/ } )
			).toHaveCount( 2 );
			if ( scheme === 'fresh' ) {
				await expectAccessibleAdmin( page );
			}
			if ( screenshotsWanted() ) {
				await attention.scrollIntoViewIfNeeded();
				await screenshot(
					page,
					`auto-update-attention-${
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

	// "Update it" opens the Translate dialog with that page.
	await page.setViewportSize( { width: 1440, height: 900 } );
	await page.goto(
		site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus' )
	);
	await page
		.locator( 'section[aria-labelledby="sitechorus-attention-title"]' )
		.getByRole( 'link', { name: /^Update it/ } )
		.first()
		.click();
	await expect(
		page.locator( '.components-modal__frame.sitechorus-translate' )
	).toContainText( 'German' );
} );
