/**
 * The texts of images and a run's row in Needs attention, in the admin:
 * "Dismiss" on the Overview's row about a run with a failed item (the plain
 * lab, so the row is never pushed out by others); the coverage card's line
 * about images that need texts, whose "Translate" opens the Translate
 * dialog with those images; the Media Library's bulk action "Translate
 * texts", which opens the Translate dialog's page with the checked images
 * and starts a run of them; the coverage line without JavaScript,
 * which leads to that page; and "Image for German pages" in an image's
 * Languages box, which chooses, changes and removes the image's German
 * image version through the media library, or without JavaScript through
 * its number field. Each with the keyboard only where people use
 * it, axe on every state and the layout check (without JavaScript, axe on
 * a copy of the page that may run it, as the other no-JS tests do). Runs are worked through
 * with WP-CLI, as Action Scheduler would; WordPress AI is backed by the
 * tests' fake AI client (tools/lab/fake-ai-client.php).
 */
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessible,
	expectAccessibleAdmin,
	expectAccessibleWithoutScripts,
	expectNoLayoutOverflow,
	holdRuns,
	imagePost,
	labWp,
	logIn,
	mediaTexts,
	queueAiAnswers,
	resetPlainLab,
	runQueue,
	shiftTabTo,
	site,
	tabTo,
} = require( './support' );

test.describe.configure( { timeout: 480_000 } );

const OVERVIEW = '/wp-admin/admin.php?page=sitechorus';
const TRANSLATE_MODAL = '.components-modal__frame.sitechorus-translate';

// Runs wait until a test works them, so every state can be checked.
test.beforeAll( () => holdRuns( 'block', true ) );
test.afterAll( () => holdRuns( 'block', false ) );

test( 'Dismiss removes a run’s row from Needs attention, with the keyboard only and axe', async ( {
	page,
} ) => {
	// The plain lab, German with English, has no other rows that could push the run's out.
	resetPlainLab();
	labWp( 'plain', [ 'plugin', 'activate', 'sitechorus' ] );
	labWp( 'plain', [
		'eval',
		'$b = new SiteChorus\\Content\\Backfill(); while ( array() !== $b->pending() ) { $b->run_batch(); }',
	] );
	labWp( 'plain', [
		'sitechorus',
		'editions',
		'create',
		'en',
		'--language=en',
		'--locale=en_US',
		'--name=English',
	] );
	// Live, so the Overview shows Needs attention instead of the first run's checklist.
	labWp( 'plain', [ 'sitechorus', 'editions', 'launch', 'en' ] );
	const post = labWp( 'plain', [
		'post',
		'list',
		'--post_type=post',
		'--post_status=publish',
		'--field=ID',
		'--posts_per_page=1',
	] ).trim();
	queueAiAnswers( 'plain', [ 'http_error' ] );
	labWp( 'plain', [
		'sitechorus',
		'translate',
		post,
		'--edition=en',
		'--source=wordpress-ai',
		'--yes',
		'--wait',
	] );

	try {
		await logIn( page, 'plain' );
		await page.goto( site( 'plain' ).at( OVERVIEW ) );

		const row = page.locator( 'ul.sc-attention-list > li', {
			// Its one item failed, so the run counts as stopped.
			hasText: 'A run into English stopped. 1 item was not translated.',
		} );
		await expect( row ).toHaveCount( 1 );
		await expect(
			row.getByRole( 'link', { name: /^Open the run/ } )
		).toBeVisible();
		const dismiss = row.getByRole( 'button', { name: /^Dismiss/ } );
		await expect( dismiss ).toBeVisible();
		await expectAccessibleAdmin( page );

		await tabTo( page, dismiss, 200 );
		await Promise.all( [
			page.waitForURL( /notice=dismissed/ ),
			page.keyboard.press( 'Enter' ),
		] );

		await expect( page.locator( '.sitechorus-admin' ) ).toContainText(
			'Removed the run from Needs attention. Its failed items can still be retried on the Jobs screen.'
		);
		await expect(
			page.locator( 'ul.sc-attention-list > li', {
				hasText: 'A run into English',
			} )
		).toHaveCount( 0 );
		await expectAccessibleAdmin( page );

		// For everyone, also on the command line; the run and its failed item stay.
		const status = JSON.parse(
			labWp( 'plain', [ 'sitechorus', 'status' ] )
		);
		expect(
			status.attention.filter( ( entry ) =>
				entry.kind.startsWith( 'run' )
			)
		).toEqual( [] );
	} finally {
		// The other tests start the plain lab where a person starts.
		resetPlainLab();
	}
} );

test( 'the coverage card names the images that need texts and translates them in the dialog', async ( {
	page,
} ) => {
	const { image } = imagePost( 'block', 'Herb spiral' );

	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( OVERVIEW ) );

	const line = page.locator( 'ul.sc-coverage-images > li', {
		hasText: /images? needs? texts in German\./,
	} );
	await expect( line ).toHaveCount( 1 );
	await expect( line ).toContainText(
		/^\d+ images? needs? texts in German\./
	);
	await expectAccessibleAdmin( page );

	// With the keyboard: the line's Translate opens the dialog with the images German misses.
	const translate = line.getByRole( 'link', {
		name: 'Translate the texts of images in German',
	} );
	await tabTo( page, translate, 300 );
	await page.keyboard.press( 'Enter' );

	const dialog = page.locator( TRANSLATE_MODAL );
	await expect( dialog ).toBeVisible();
	await expect( dialog ).toContainText(
		/Image texts missing in German: \d+ images?\./
	);
	await expect( dialog.locator( 'input[value="manual"]' ) ).toHaveCount( 0 );
	const start = dialog.getByRole( 'button', {
		name: /^Translate \d+ images?$/,
	} );
	await expect( start ).toBeEnabled( { timeout: 20_000 } );
	await expect(
		dialog.locator( '[data-sitechorus-estimate]' )
	).toContainText( /\d+ images?, about/ );
	await expect( dialog ).toContainText(
		'Texts the images already have in these languages are kept.'
	);
	await expect( dialog ).not.toContainText(
		'Translations are published right away'
	);
	await expectAccessibleAdmin( page );

	await tabTo( page, start, 40 );
	await page.keyboard.press( 'Enter' );
	runQueue( 'block' );

	// A finished image links to the image, whose Languages box shows its texts.
	const done = dialog.locator( '.sc-translate-lines li', {
		hasText: 'Herb spiral',
	} );
	await expect( done ).toContainText( /^Done: Herb spiral · Open/, {
		timeout: 20_000,
	} );
	await expect( done.getByRole( 'link' ) ).toHaveAttribute(
		'href',
		new RegExp( `post\\.php\\?action=edit&post=${ image }$` )
	);
	await expectAccessibleAdmin( page );
	expect( mediaTexts( 'block', image ).de.alt ).toBe(
		'DE A photo of the herb spiral'
	);

	// Closed, the Overview reloads: German needs no image texts any more.
	const close = dialog
		.locator( '.sc-dialog-foot' )
		.getByRole( 'button', { name: 'Close' } );
	await tabTo( page, close, 30 );
	await page.keyboard.press( 'Enter' );
	await expect( dialog ).toHaveCount( 0 );
	await expect(
		page.locator( 'ul.sc-coverage-images > li', {
			hasText: 'texts in German.',
		} )
	).toHaveCount( 0, { timeout: 20_000 } );
} );

test( 'the Media Library’s bulk action translates the texts of the checked images, with the keyboard only', async ( {
	page,
} ) => {
	const first = imagePost( 'block', 'Bean trellis', true ).image;
	const second = imagePost( 'block', 'Water butt', true ).image;

	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( '/wp-admin/upload.php?mode=list' ) );

	for ( const id of [ second, first ] ) {
		const box = page.locator( `#cb-select-${ id }` );
		await tabTo( page, box, 300 );
		await page.keyboard.press( 'Space' );
		await expect( box ).toBeChecked();
	}

	// "Translate texts" sits with WordPress's own bulk actions above the list.
	const bulk = page.locator( '#bulk-action-selector-top' );
	await shiftTabTo( page, bulk, 300 );
	for (
		let presses = 0;
		presses < 8 &&
		( await bulk.inputValue() ) !== 'sitechorus_translate_texts';
		presses++
	) {
		await page.keyboard.press( 'ArrowDown' );
	}
	await expect( bulk ).toHaveValue( 'sitechorus_translate_texts' );
	await expect( bulk.locator( 'option:checked' ) ).toHaveText(
		'Translate texts'
	);
	await expectAccessible( page, '#bulk-action-selector-top' );
	await tabTo( page, page.locator( '#doaction' ), 5 );
	await Promise.all( [
		page.waitForURL( /page=sitechorus-translations&view=translate/ ),
		page.keyboard.press( 'Enter' ),
	] );

	// The Translate dialog's page, with both images: never a filter of Translations.
	const url = new URL( page.url() );
	expect( url.searchParams.get( 'from' ) ).toBe( 'media' );
	expect( url.searchParams.get( 'objects' ).split( ',' ).sort() ).toEqual(
		[ `media:${ first }`, `media:${ second }` ].sort()
	);
	await expect( page.locator( '.sc-translate-what' ) ).toContainText(
		/^2 images into /
	);
	await expect(
		page.locator( 'input[name="source"][value="manual"]' )
	).toHaveCount( 0 );
	await expect(
		page.getByRole( 'link', { name: 'Media Library' } ).first()
	).toBeVisible();
	await expectAccessibleAdmin( page );

	const body = page.locator( '[data-sitechorus-dialog-body]' );
	const ai = body.locator( 'input[name="source"][value="wordpress-ai"]' );
	if ( ! ( await ai.isChecked() ) ) {
		await tabTo( page, ai, 200 );
		await page.keyboard.press( 'Space' );
		const estimate = body.getByRole( 'button', {
			name: 'Show the estimate',
		} );
		await tabTo( page, estimate, 60 );
		await Promise.all( [
			page.waitForLoadState( 'load' ),
			page.keyboard.press( 'Enter' ),
		] );
	}
	await expect( page.locator( '.sc-translate-estimate' ) ).toContainText(
		'2 images, about'
	);
	const start = body.getByRole( 'button', {
		name: /^Translate \d+ images into \d+ languages$/,
	} );
	await expect( start ).toBeEnabled();
	await tabTo( page, start, 200 );
	await Promise.all( [
		page.waitForURL( /page=sitechorus-jobs&job=/ ),
		page.keyboard.press( 'Enter' ),
	] );
	await expectAccessibleAdmin( page );

	runQueue( 'block' );
	await page.reload();
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done', {
		timeout: 20_000,
	} );
	await expect(
		page.locator( 'table.sc-table tr', { hasText: 'Bean trellis' } ).first()
	).toContainText( 'Image texts' );
	await expectAccessibleAdmin( page );

	const texts = mediaTexts( 'block', first );
	expect( texts.de.alt ).toBe( 'DE A photo of the bean trellis' );
	expect( texts.de.title ).toBe( 'DE Bean trellis' );
} );

test( 'without JavaScript the coverage line leads to the Translate dialog’s page with the images @no-js', async ( {
	page,
} ) => {
	imagePost( 'block', 'Cold frame' );

	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( OVERVIEW ) );

	const line = page.locator( 'ul.sc-coverage-images > li', {
		hasText: /texts in German\./,
	} );
	await expect( line ).toHaveCount( 1 );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	await Promise.all( [
		page.waitForURL( /view=translate&media=missing&editions=de/ ),
		line
			.getByRole( 'link', {
				name: 'Translate the texts of images in German',
			} )
			.click(),
	] );
	await expect( page.locator( '.sc-translate-what' ) ).toContainText(
		/^Image texts missing in German: \d+ images?\./
	);
	await expect( page.locator( '.sitechorus-admin' ) ).toContainText(
		'Texts the images already have in these languages are kept.'
	);
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );

	const body = page.locator( '[data-sitechorus-dialog-body]' );
	const ai = body.locator( 'input[name="source"][value="wordpress-ai"]' );
	if ( ! ( await ai.isChecked() ) ) {
		await ai.check();
		await Promise.all( [
			page.waitForLoadState( 'load' ),
			body.getByRole( 'button', { name: 'Show the estimate' } ).click(),
		] );
	}
	await Promise.all( [
		page.waitForURL( /page=sitechorus-jobs&job=/ ),
		body.getByRole( 'button', { name: /^Translate \d+ images?$/ } ).click(),
	] );

	runQueue( 'block' );
	await page.reload();
	await expect( page.locator( '.sc-head .sc-chip' ) ).toHaveText( 'Done', {
		timeout: 20_000,
	} );
	await expectAccessibleWithoutScripts( page, [ '.wrap.sitechorus-admin' ] );
} );

/**
 * Images for the version tests: copies of a seed image with their sizes,
 * by title.
 *
 * @param {string[]} titles Titles.
 * @return {number[]} Attachment IDs, in the order of the titles.
 */
function versionImages( titles ) {
	const code = [
		"$source = get_attached_file( (int) ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'name' => 'compost-heap', 'numberposts' => 1, 'fields' => 'ids' ) )[0] ?? 0 ) );",
		"require_once ABSPATH . 'wp-admin/includes/image.php';",
		'$ids = array();',
		`foreach ( ${ JSON.stringify(
			titles
		) } as $title ) { $bits = wp_upload_bits( sanitize_title( $title ) . '.png', null, (string) file_get_contents( $source ) ); $id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => $title, 'post_status' => 'inherit' ), $bits['file'] ); wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $bits['file'] ) ); $ids[] = $id; }`,
		'echo wp_json_encode( $ids );',
	].join( ' ' );
	const lines = labWp( 'block', [ 'eval', code ] ).trim().split( '\n' );
	return JSON.parse( lines[ lines.length - 1 ] );
}

/**
 * The German image version of an image, as WP-CLI reports it.
 *
 * @param {number} id Attachment ID.
 * @return {number|null} The version's ID.
 */
function germanVersion( id ) {
	const versions = JSON.parse(
		labWp( 'block', [ 'sitechorus', 'media', 'versions', String( id ) ] )
	).versions.filter( ( entry ) => entry.edition === 'de' );
	return versions.length ? versions[ 0 ].image.id : null;
}

/**
 * Picks an image in WordPress's media library, opened by "Choose another
 * image" or "Change": WordPress's own dialog, searched by title.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                          title Title of the image.
 */
async function pickInMediaLibrary( page, title ) {
	const modal = page.locator( '.media-modal:visible' );
	await expect( modal ).toBeVisible();
	await expect( modal.locator( '.media-frame-title h1' ) ).toHaveText(
		'Image for German pages'
	);
	await modal.locator( '#media-search-input' ).fill( title );
	await expect( modal.locator( 'li.attachment' ) ).toHaveCount( 1, {
		timeout: 20_000,
	} );
	await modal.locator( 'li.attachment' ).first().click();
	await modal.getByRole( 'button', { name: 'Use this image' } ).click();
	await expect( modal ).toBeHidden();
}

test( 'an image’s Languages box chooses, changes and removes its German image version', async ( {
	page,
} ) => {
	const [ image, first, second ] = versionImages( [
		'Seed packet',
		'Samentüte',
		'Saatgutbeutel',
	] );

	await logIn( page, 'block' );
	const edit = site( 'block' ).at(
		`/wp-admin/post.php?post=${ image }&action=edit`
	);
	await page.goto( edit );

	const box = page.locator( '[data-sitechorus-media-version]', {
		hasText: 'Image for German pages',
	} );
	await expect( box ).toContainText( 'The same image' );
	await expect( box ).toContainText(
		"German pages show the image you choose here wherever this one appears, with this image's texts."
	);
	// With JavaScript the media library replaces the number field.
	await expect( box.getByLabel( 'ID of the image to show' ) ).toBeHidden();
	await expect( box.getByRole( 'button', { name: 'Remove' } ) ).toBeHidden();
	await expectAccessible( page, '#sitechorus-media-texts' );
	await expectNoLayoutOverflow( page );

	// Choose: with the keyboard up to WordPress's own media library.
	const choose = box.getByRole( 'button', { name: 'Choose another image' } );
	await tabTo( page, choose, 400 );
	await page.keyboard.press( 'Enter' );
	await pickInMediaLibrary( page, 'Samentüte' );

	await expect( box.locator( 'strong' ) ).toHaveText( 'Samentüte' );
	const change = box.getByRole( 'button', { name: 'Change' } );
	await expect( change ).toBeFocused();
	await expect( box.getByRole( 'button', { name: 'Remove' } ) ).toBeVisible();
	await expect(
		box.locator( 'input[data-sitechorus-media-version-id]' )
	).toHaveValue( String( first ) );
	await expectAccessible( page, '#sitechorus-media-texts' );

	await Promise.all( [
		page.waitForLoadState( 'load' ),
		page.locator( '#publish' ).click(),
	] );
	expect( germanVersion( image ) ).toBe( first );
	await expect( box.locator( 'strong' ) ).toHaveText( 'Samentüte' );
	await expectAccessible( page, '#sitechorus-media-texts' );
	await expectNoLayoutOverflow( page );

	// Change.
	await tabTo( page, box.getByRole( 'button', { name: 'Change' } ), 400 );
	await page.keyboard.press( 'Enter' );
	await pickInMediaLibrary( page, 'Saatgutbeutel' );
	await expect( box.locator( 'strong' ) ).toHaveText( 'Saatgutbeutel' );
	await Promise.all( [
		page.waitForLoadState( 'load' ),
		page.locator( '#publish' ).click(),
	] );
	expect( germanVersion( image ) ).toBe( second );

	// The version's own box says which image it stands in for.
	await page.goto(
		site( 'block' ).at( `/wp-admin/post.php?post=${ second }&action=edit` )
	);
	await expect( page.locator( '#sitechorus-media-texts' ) ).toContainText(
		'German pages show this image instead of "Seed packet".'
	);
	await expectAccessible( page, '#sitechorus-media-texts' );

	// Remove: the same image again.
	await page.goto( edit );
	const remove = box.getByRole( 'button', { name: 'Remove' } );
	await tabTo( page, remove, 400 );
	await page.keyboard.press( 'Enter' );
	await expect( box ).toContainText( 'The same image' );
	await expect(
		box.getByRole( 'button', { name: 'Choose another image' } )
	).toBeFocused();
	await expect( remove ).toBeHidden();
	await Promise.all( [
		page.waitForLoadState( 'load' ),
		page.locator( '#publish' ).click(),
	] );
	expect( germanVersion( image ) ).toBeNull();
	await expectAccessible( page, '#sitechorus-media-texts' );
} );

test( 'without JavaScript the Languages box sets and removes a German image version by its ID @no-js', async ( {
	page,
} ) => {
	const [ image, version ] = versionImages( [ 'Garden map', 'Gartenplan' ] );

	await logIn( page, 'block' );
	await page.goto(
		site( 'block' ).at( `/wp-admin/post.php?post=${ image }&action=edit` )
	);

	const box = page.locator( '[data-sitechorus-media-version]', {
		hasText: 'Image for German pages',
	} );
	const field = box.getByLabel( 'ID of the image to show' );
	await expect( field ).toBeVisible();
	await expect(
		box.getByRole( 'button', { name: 'Choose another image' } )
	).toBeHidden();
	await expectAccessibleWithoutScripts( page, [ '#sitechorus-media-texts' ] );

	await field.fill( String( version ) );
	await Promise.all( [
		page.waitForLoadState( 'load' ),
		page.locator( '#publish' ).click(),
	] );
	expect( germanVersion( image ) ).toBe( version );
	await expect( box.locator( 'strong' ) ).toHaveText( 'Gartenplan' );
	await expect( field ).toHaveValue( String( version ) );

	// The image itself is refused, with the sentence on the next screen.
	await field.fill( String( image ) );
	await Promise.all( [
		page.waitForLoadState( 'load' ),
		page.locator( '#publish' ).click(),
	] );
	await expect( page.locator( '.sitechorus-media-texts' ) ).toContainText(
		'The version must be another image than "Garden map" itself.'
	);
	expect( germanVersion( image ) ).toBe( version );

	await field.fill( '' );
	await Promise.all( [
		page.waitForLoadState( 'load' ),
		page.locator( '#publish' ).click(),
	] );
	expect( germanVersion( image ) ).toBeNull();
	await expect( box ).toContainText( 'The same image' );
} );
