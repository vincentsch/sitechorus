/**
 * The switcher as a classic menu item on the classic lab (Twenty Twenty-One,
 * at a desktop width where its primary menu is horizontal), in German (left
 * to right) and Arabic (right to left): the seed's `list` layout as one menu
 * item per language, then the `dropdown` layout as a parent item whose
 * languages open in the theme's own submenu, walked with the keyboard
 * through the theme's submenu toggle.
 */
const { test, expect } = require( '@playwright/test' );
const {
	expectAccessible,
	expectNoCookies,
	pathOf,
	restoreMenuItems,
	setMenuLayout,
	site,
	tabTo,
} = require( './support' );

const EDITIONS = [
	{ id: 'de', label: 'German, left to right', dir: 'ltr', name: 'Deutsch' },
	{ id: 'ar', label: 'Arabic, right to left', dir: 'rtl', name: 'العربية' },
];
const DIRECTIONS = { en: 'ltr', de: 'ltr', nl: 'ltr', ar: 'rtl' };
const MENU = '#site-navigation';

/**
 * Checks the language entries of the menu: each a menu item with the
 * Polylang classes, links to the page's versions with hreflang and lang,
 * the current language marked and not a link, and no French.
 *
 * @param {import('@playwright/test').Locator} entries The language menu items.
 * @param {Object}                             edition The page's edition.
 */
async function expectMenuEntries( entries, edition ) {
	const versions = site( 'classic' ).seed.switcher;
	await expect( entries ).toHaveCount( Object.keys( versions ).length + 1 ); // And the Dutch home.

	for ( const [ id, address ] of Object.entries( versions ) ) {
		const entry = entries.filter( {
			has: entries.page().locator( `a[lang="${ id }"]` ),
		} );
		await expect( entry ).toHaveClass(
			new RegExp( `\\bmenu-item\\b.*\\blang-item lang-item-${ id }\\b` )
		);
		const link = entry.locator( '> a' );
		await expect( link ).toHaveAttribute( 'lang', id );

		if ( id === edition.id ) {
			await expect( entry ).toHaveClass( /\bcurrent-lang\b/ );
			await expect( link ).toHaveAttribute( 'aria-current', 'true' );
			await expect( link ).not.toHaveAttribute( 'href' );
			continue;
		}

		await expect( entry ).not.toHaveClass( /\bcurrent-lang\b/ );
		await expect( link ).toHaveAttribute( 'hreflang', id );
		expect( pathOf( await link.getAttribute( 'href' ) ) ).toBe( address );
		if ( DIRECTIONS[ id ] === edition.dir ) {
			await expect( link ).not.toHaveAttribute( 'dir' );
		} else {
			await expect( link ).toHaveAttribute( 'dir', DIRECTIONS[ id ] );
		}
	}

	await expect( entries.page().locator( '.lang-item-fr' ) ).toHaveCount( 0 );
	await expect( entries.page().locator( '[hreflang="fr"]' ) ).toHaveCount(
		0
	);
}

test.use( { viewport: { width: 1440, height: 900 } } );

for ( const edition of EDITIONS ) {
	const address = () =>
		site( 'classic' ).at( site( 'classic' ).seed.switcher[ edition.id ] );

	test.describe( `Menu item, list layout (${ edition.label })`, () => {
		test( 'one menu item per language with lang, hreflang and the Polylang classes', async ( {
			page,
			context,
		} ) => {
			await page.goto( address() );
			await expect( page.locator( 'html' ) ).toHaveAttribute(
				'dir',
				edition.dir
			);
			const entries = page.locator(
				`${ MENU } #primary-menu-list > li.lang-item`
			);
			await expectMenuEntries( entries, edition );
			await expect(
				page.locator( `${ MENU } li.lang-item-${ edition.id }` )
			).toHaveClass(
				new RegExp(
					`\\blang-item lang-item-${ edition.id } current-lang\\b`
				)
			);

			// Reached with Tab like the menu's other links.
			const links = page.locator( `${ MENU } li.lang-item > a[href]` );
			await tabTo( page, links.first() );
			for ( let index = 1; index < ( await links.count() ); index++ ) {
				await page.keyboard.press( 'Tab' );
				await expect( links.nth( index ) ).toBeFocused();
			}

			await expectAccessible( page, `${ MENU } .lang-item` );
			await expectNoCookies( context );
		} );
	} );

	test.describe( `Menu item, dropdown layout (${ edition.label })`, () => {
		let before;

		test.beforeAll( () => {
			before = setMenuLayout( 'dropdown' );
		} );

		test.afterAll( () => {
			if ( before ) {
				restoreMenuItems( before );
			}
		} );

		test( "a parent item with the languages in the theme's submenu, opened and walked with the keyboard", async ( {
			page,
			context,
		} ) => {
			await page.goto( address() );
			const parent = page.locator(
				`${ MENU } #primary-menu-list > li.lang-item`
			);
			await expect( parent ).toHaveCount( 1 );
			await expect( parent ).toHaveClass( /\bmenu-item-has-children\b/ );
			await expect( parent ).toHaveClass(
				new RegExp(
					`\\blang-item lang-item-${ edition.id } current-lang\\b`
				)
			);
			const toggleLink = parent.locator( '> a' );
			await expect( toggleLink ).toHaveText( edition.name );
			await expect( toggleLink ).toHaveAttribute( 'lang', edition.id );
			await expect( toggleLink ).not.toHaveAttribute( 'hreflang' );

			const entries = parent.locator( '> ul.sub-menu > li.lang-item' );
			await expectMenuEntries( entries, edition );

			// Twenty Twenty-One's own submenu toggle opens it.
			const button = parent.locator( '> button.sub-menu-toggle' );
			const links = parent.locator( '> ul.sub-menu a[href]' );
			await expect( button ).toHaveAttribute( 'aria-expanded', 'false' );
			await expect( links.first() ).toBeHidden();

			await tabTo( page, button );
			await page.keyboard.press( 'Enter' );
			await expect( button ).toHaveAttribute( 'aria-expanded', 'true' );
			for ( let index = 0; index < ( await links.count() ); index++ ) {
				await page.keyboard.press( 'Tab' );
				await expect( links.nth( index ) ).toBeFocused();
				await expect( links.nth( index ) ).toBeVisible();
			}
			await expectAccessible( page, `${ MENU } .lang-item` );

			// Space opens it too.
			await page.reload();
			await tabTo( page, button );
			await page.keyboard.press( 'Space' );
			await expect( button ).toHaveAttribute( 'aria-expanded', 'true' );
			await page.keyboard.press( 'Tab' );
			await expect( links.first() ).toBeFocused();
			await expect( links.first() ).toBeVisible();

			await expectNoCookies( context );
		} );
	} );
}
