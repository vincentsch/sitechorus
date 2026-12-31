/**
 * Details of what people see on the front end of the block lab: the
 * "(hidden)" marker of a hidden language in the switcher, set apart from
 * the language's name and shown only to people who may see hidden
 * languages; the admin bar's Languages node still there at 390 px; the
 * suggestion bar reserving its height, so it never covers the last line
 * of a short page; and a password-protected page whose translation asks
 * for the same password. Anonymous visitors get no cookie.
 */
const { test, expect } = require( '@playwright/test' );
const {
	expectNoCookies,
	expectOnlyOwnHosts,
	labWp,
	logIn,
	preferLanguages,
	site,
} = require( './support' );

// No page loads a file from a host other than the lab's and WordPress's own.
expectOnlyOwnHosts( test );

// The block theme's header carries a switcher on every page.
const HEADER = 'header .sitechorus-switcher';

test( 'the hidden-language marker is set apart from the name and only editors get it', async ( {
	page,
	context,
	browser,
} ) => {
	const { tomatoes } = site( 'block' ).seed;

	// Anonymous: no hidden language at all, and no cookie.
	const visitor = await browser.newContext();
	const anonymous = await visitor.newPage();
	await anonymous.goto( site( 'block' ).at( tomatoes.de ) );
	await expect( anonymous.locator( HEADER ).first() ).toBeVisible();
	await expect(
		anonymous.locator( '.sitechorus-switcher__hidden' )
	).toHaveCount( 0 );
	await expect( anonymous.locator( 'a[hreflang="fr"]' ) ).toHaveCount( 0 );
	await expectNoCookies( visitor );
	await visitor.close();

	// An administrator sees French with its marker, a space apart.
	await logIn( page, 'block' );
	await page.goto( site( 'block' ).at( tomatoes.de ) );
	const marker = page.locator( '.sitechorus-switcher__hidden' ).first();
	await expect( marker ).toHaveText( '(hidden)' );
	const item = marker.locator( 'xpath=..' );
	await expect( item ).toHaveText( /\S \(hidden\)$/ );
	const gap = await marker.evaluate( ( element ) => {
		const name = element.previousSibling;
		const range = element.ownerDocument.createRange();
		range.selectNodeContents( name );
		const before = range.getBoundingClientRect();
		const after = element.getBoundingClientRect();
		const rtl = window.getComputedStyle( element ).direction === 'rtl';
		return rtl ? before.left - after.right : after.left - before.right;
	} );
	expect( gap, 'space between the name and the marker' ).toBeGreaterThan( 2 );
	const looks = await marker.evaluate( ( element ) => {
		const own = window.getComputedStyle( element );
		const parent = window.getComputedStyle( element.parentElement );
		return {
			smaller: parseFloat( own.fontSize ) < parseFloat( parent.fontSize ),
			quieter: Number( own.opacity ) < 1,
		};
	} );
	expect( looks ).toEqual( { smaller: true, quieter: true } );
	await context.clearCookies();
} );

test( 'the admin bar keeps its Languages node at 390 px', async ( {
	page,
} ) => {
	await logIn( page, 'block' );
	await page.setViewportSize( { width: 390, height: 844 } );
	await page.goto( site( 'block' ).at( site( 'block' ).seed.tomatoes.en ) );
	const node = page.locator( '#wp-admin-bar-sitechorus-languages' );
	await expect( node ).toBeVisible();
	const box = await node.locator( '> .ab-item' ).boundingBox();
	expect( box.x + box.width ).toBeLessThanOrEqual( 390 );
	// The icon and the code instead of the words, which screen readers still read.
	await expect( node.locator( '> .ab-item .sitechorus-ab-code' ) ).toHaveText(
		'EN'
	);
	await expect(
		node.locator( '> .ab-item .sitechorus-ab-code' )
	).toBeVisible();
	await expect( node.locator( '> .ab-item' ) ).toContainText(
		'Languages: English'
	);
	// The account menu stays in the bar, on its one line.
	const bar = await page.locator( '#wpadminbar' ).boundingBox();
	const account = await page
		.locator( '#wp-admin-bar-my-account > .ab-item' )
		.boundingBox();
	expect( account.y ).toBeLessThan( bar.y + bar.height );
	expect( account.x + account.width ).toBeLessThanOrEqual( 390 );
	expect( Math.abs( box.y - account.y ) ).toBeLessThan( 1 );
	// A tap opens its list, as WordPress opens the bar's other menus.
	await node.locator( '> .ab-item' ).click();
	const first = node.locator( '.ab-sub-wrapper a' ).first();
	await expect( first ).toBeVisible();
	// The list fits the screen: nothing is cut off at its edge.
	const list = await node.locator( '.ab-sub-wrapper' ).first().boundingBox();
	expect( list.x ).toBeGreaterThanOrEqual( 0 );
	expect( list.x + list.width ).toBeLessThanOrEqual( 390 );
} );

test( 'the suggestion bar never covers the last line of a short page', async ( {
	page,
	context,
} ) => {
	await page.setViewportSize( { width: 390, height: 844 } );
	await preferLanguages( page, [ 'en' ] );
	await page.goto( site( 'block' ).at( site( 'block' ).seed.tomatoes.de ) );
	const bar = page.locator( '.sitechorus-suggest' );
	await expect( bar.locator( '.sitechorus-suggest__go' ) ).toBeVisible();

	await page.evaluate( () =>
		window.scrollTo( 0, document.documentElement.scrollHeight )
	);
	const covered = await page.evaluate( () => {
		const suggestion = document.querySelector( '.sitechorus-suggest' );
		const top = suggestion.getBoundingClientRect().top;
		// The page's last visible text, outside the bar and its space.
		const walker = document.createTreeWalker(
			document.body,
			window.NodeFilter.SHOW_TEXT,
			{
				acceptNode: ( node ) =>
					node.textContent.trim() &&
					! suggestion.contains( node ) &&
					! node.parentElement.closest(
						'script, style, #wpadminbar'
					) &&
					node.parentElement.getClientRects().length
						? window.NodeFilter.FILTER_ACCEPT
						: window.NodeFilter.FILTER_REJECT,
			}
		);
		let last = null;
		while ( walker.nextNode() ) {
			last = walker.currentNode;
		}
		const range = document.createRange();
		range.selectNodeContents( last );
		return range.getBoundingClientRect().bottom > top + 1;
	} );
	expect( covered, 'the last line is above the bar' ).toBe( false );

	// "No thanks" takes the reserved space away again.
	const space = page.locator( '.sitechorus-suggest__space' );
	await expect( space ).toHaveCount( 1 );
	expect( ( await space.boundingBox() ).height ).toBeCloseTo(
		( await bar.boundingBox() ).height,
		0
	);
	await bar.locator( '.sitechorus-suggest__close' ).click();
	await expect( bar ).toHaveCount( 0 );
	await expect( space ).toHaveCount( 0 );
	await expectNoCookies( context );
} );

test( 'a password-protected page and its translation both ask for the password', async ( {
	browser,
} ) => {
	// A protected published page, copied into German as SiteChorus copies it.
	const made = JSON.parse(
		labWp( 'block', [
			'eval',
			[
				'$post = wp_insert_post( wp_slash( array( "post_type" => "page", "post_status" => "publish", "post_title" => "Members area", "post_password" => "tomato-club", "post_content" => "<!-- wp:paragraph -->\\n<p>The seed swap is on Saturday.</p>\\n<!-- /wp:paragraph -->" ) ) );',
				'$copy = ( new SiteChorus\\Content\\PostCopier() )->copy( SiteChorus\\Security\\Actor::user( get_user_by( "login", "admin" )->ID ), $post, "de", "publish" );',
				'echo wp_json_encode( array( "ids" => array( $post, (int) $copy["post_id"] ), "addresses" => array( get_permalink( $post ), get_permalink( (int) $copy["post_id"] ) ) ) );',
			].join( ' ' ),
		] ).trim()
	);

	try {
		expect( made.addresses[ 1 ] ).toContain( '/de/' );

		// A fresh, logged-out visitor gets WordPress's password form at both addresses.
		const visitor = await browser.newContext();
		const anonymous = await visitor.newPage();
		for ( const address of made.addresses ) {
			const response = await anonymous.goto( address );
			expect( response.status(), address ).toBe( 200 );
			await expect(
				anonymous.locator( 'form.post-password-form' )
			).toBeVisible();
			expect( await response.text(), address ).not.toContain(
				'The seed swap is on Saturday.'
			);
		}
		await expectNoCookies( visitor );
		await visitor.close();
	} finally {
		for ( const id of made.ids ) {
			labWp( 'block', [ 'post', 'delete', String( id ), '--force' ] );
		}
	}
} );
