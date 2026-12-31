/**
 * The link to "this page in the other languages" named by each version's
 * own title, in the footer of both labs (`[sitechorus_switcher
 * names="title" current="hide"]`: a saved footer template part in Twenty
 * Twenty-Five, a text widget in Twenty Twenty-One): the titles and their
 * accessible names in their own language, the keyboard, axe and no
 * cookies for visitors. Screenshots at 390, 768 and 1440 px, light and
 * dark, with SITECHORUS_BROWSER_SCREENSHOTS.
 */
const { test, expect } = require( '@playwright/test' );
const {
	WIDTHS,
	classicWp,
	expectAccessible,
	expectNoCookies,
	pathOf,
	preferLanguages,
	screenshot,
	screenshotsWanted,
	site,
	tabTo,
} = require( './support' );

const FOOTERS = {
	block: 'footer nav.sitechorus-switcher',
	classic: '.widget-area nav.sitechorus-switcher',
};

// The switcher page's versions: title, the language's own name, direction.
const VERSIONS = {
	en: { title: 'Language switcher', name: 'English', dir: 'ltr' },
	de: { title: 'Sprachwahl', name: 'Deutsch', dir: 'ltr' },
	ar: { title: 'اختيار اللغة', name: 'العربية', dir: 'rtl' },
};

for ( const theme of [ 'block', 'classic' ] ) {
	test.describe( `Footer link named by title (${ theme } theme)`, () => {
		test( 'each other version is named by its own title, in its language', async ( {
			page,
			context,
		} ) => {
			const { seed, at } = site( theme );
			await page.goto( at( seed.switcher.en ) );
			const footer = page.locator( FOOTERS[ theme ] );

			await expect( footer ).toHaveCount( 1 );
			await expect( footer.locator( '.current-lang' ) ).toHaveCount( 0 );
			await expect( footer.locator( '.lang-item-fr' ) ).toHaveCount( 0 );

			for ( const id of [ 'de', 'ar' ] ) {
				const link = footer.locator( `li.lang-item-${ id } > a` );
				await expect( link ).toHaveAccessibleName(
					`${ VERSIONS[ id ].title } (${ VERSIONS[ id ].name })`
				);
				await expect( link ).toHaveAttribute( 'lang', id );
				await expect( link ).toHaveAttribute( 'hreflang', id );
				expect( pathOf( await link.getAttribute( 'href' ) ) ).toBe(
					seed.switcher[ id ]
				);
				if ( VERSIONS[ id ].dir === 'rtl' ) {
					await expect( link ).toHaveAttribute( 'dir', 'rtl' );
				} else {
					await expect( link ).not.toHaveAttribute( 'dir' );
				}
			}

			await expectNoCookies( context );
		} );

		test( 'the keyboard walks the links and follows one; the way back is named in English', async ( {
			page,
			context,
		} ) => {
			const { seed, at } = site( theme );
			await page.goto( at( seed.switcher.en ) );
			const links = page.locator( `${ FOOTERS[ theme ] } a[href]` );

			await tabTo( page, links.first(), 200 );
			for ( let index = 1; index < ( await links.count() ); index++ ) {
				await page.keyboard.press( 'Tab' );
				await expect( links.nth( index ) ).toBeFocused();
			}

			await links.first().focus();
			await Promise.all( [
				page.waitForURL( at( seed.switcher.de ) ),
				page.keyboard.press( 'Enter' ),
			] );
			const back = page.locator(
				`${ FOOTERS[ theme ] } li.lang-item-en > a`
			);
			await expect( back ).toHaveAccessibleName(
				`${ VERSIONS.en.title } (${ VERSIONS.en.name })`
			);
			expect( pathOf( await back.getAttribute( 'href' ) ) ).toBe(
				seed.switcher.en
			);

			await expectAccessible( page, FOOTERS[ theme ] );
			await expectNoCookies( context );
		} );

		test( 'axe finds no problem in the footer link', async ( { page } ) => {
			const { seed, at } = site( theme );
			for ( const id of [ 'en', 'ar' ] ) {
				await page.goto( at( seed.switcher[ id ] ) );
				await expectAccessible( page, FOOTERS[ theme ] );
			}
		} );
	} );
}

test.describe( 'Footer link named by title, screenshots', () => {
	test.skip(
		! screenshotsWanted(),
		'Set SITECHORUS_BROWSER_SCREENSHOTS to a directory to take screenshots.'
	);

	for ( const width of WIDTHS ) {
		test.describe( `at ${ width } px`, () => {
			test.use( { viewport: { width, height: 900 } } );

			test( 'light, both themes', async ( { page } ) => {
				for ( const theme of [ 'block', 'classic' ] ) {
					const { seed, at } = site( theme );
					await preferLanguages( page, [ 'de' ] );
					await page.goto( at( seed.switcher.de ) );
					await page
						.locator( FOOTERS[ theme ] )
						.scrollIntoViewIfNeeded();
					await screenshot(
						page,
						`footer-title-switcher-${ theme }-${ width }`
					);
				}
			} );

			test( 'dark, Twenty Twenty-One', async ( { page } ) => {
				// Twenty Twenty-One follows the visitor's dark scheme once
				// the site allows it.
				classicWp( [
					'theme',
					'mod',
					'set',
					'respect_user_color_preference',
					'1',
				] );
				try {
					await page.emulateMedia( { colorScheme: 'dark' } );
					const { seed, at } = site( 'classic' );
					await preferLanguages( page, [ 'de' ] );
					await page.goto( at( seed.switcher.de ) );
					await page
						.locator( FOOTERS.classic )
						.scrollIntoViewIfNeeded();
					await screenshot(
						page,
						`footer-title-switcher-classic-dark-${ width }`
					);
				} finally {
					classicWp( [
						'theme',
						'mod',
						'remove',
						'respect_user_color_preference',
					] );
				}
			} );
		} );
	}
} );
