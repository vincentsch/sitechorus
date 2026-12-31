/**
 * The language switcher in the block theme's header on a phone. At 390 px,
 * in each layout the block offers, from left to right (German) and from
 * right to left (Arabic), with the lab's four languages: the switcher's box
 * ends inside the screen, every language link can be seen and clicked, the
 * site title is not cut, the list keeps the width of about two language
 * names (no narrow column beside the menu button) and two links on a row
 * wherever two neighbours fit, and the dropdown's open list stays inside the
 * screen.
 *
 * The header is the lab's own (site logo, title, navigation and the switcher
 * "Add to the header" placed after the navigation), with its navigation
 * folding into a menu button on phones, as Twenty Twenty-Five's header does
 * (tools/lab/header-scenario.php). The seed's navigation never folds, which
 * leaves no room for anything beside it at 390 px. The step puts the header
 * back afterwards.
 *
 * The dropdown's open list in rows of each alignment and in headers built
 * like WordPress's default themes' (the scenario's `row` step), from left
 * to right and from right to left, at 390, 768 and 1280 px: the dropdown's
 * script places the open list when it opens, so in every shape it lies
 * inside the screen and every language link can be clicked (the point at
 * the link's centre hits the link). Where the switcher's place decides the
 * edge, the list opens from the switcher's end edge (a right-aligned row,
 * or a `space-between` row that does not wrap) or its start edge (a
 * left-aligned row, alone or after a short text, and at 390 px a
 * `space-between` header that wraps the switcher onto a line of its own).
 * In the headers built like Twenty Twenty-Three's and Twenty Twenty-Four's
 * (with the lab's long title, and with a short one) and in Twenty
 * Twenty-Five's own, the switcher sits where "Add to the header" puts it,
 * after the navigation in its group.
 * Without JavaScript, the stylesheet's placement stays: at the end of a
 * row that may wrap, the list opens from the switcher's start edge.
 *
 * In the header built like Twenty Twenty-Four's with a short title at
 * 390 px, with the open list made wider than the room on either side of the
 * switcher (how much room there is depends on the machine's fonts), the
 * stylesheet's place reaches past the screen in both directions. The script
 * places the list in the same step as it opens, by a click, Enter or
 * ArrowDown, so the browser draws it in its place at once and reports no
 * layout shift of it.
 *
 * On a computer, "Add to the header" leaves the menu as it was: in the
 * headers of Twenty Twenty-Five, Twenty Twenty-Four and Twenty Twenty-Three
 * with short language names (codes, shorter than the least width the list
 * keeps on a phone), the menu's links and the switcher stay on one line
 * while the row has room, the switcher is no wider than its names, and its
 * text has the menu's size.
 */
const path = require( 'path' );
const { test, expect } = require( '@playwright/test' );
const { labWp, site } = require( './support' );

const WIDTH = 390;
const SWITCHER = 'header .sitechorus-switcher';
const PAGES = [
	{ language: 'de', direction: 'ltr' },
	{ language: 'ar', direction: 'rtl' },
];

/**
 * A step of tools/lab/header-scenario.php on the block lab.
 *
 * @param {...string} args Step and its arguments.
 * @return {string} What it printed.
 */
function headerStep( ...args ) {
	return labWp( 'block', [
		'eval-file',
		path.join(
			__dirname,
			'..',
			'..',
			'tools',
			'lab',
			'header-scenario.php'
		),
		...args,
	] ).trim();
}

/**
 * Shown elements of the header that run past an edge of the screen.
 * Visually hidden text is left out.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<string[]>} Their selectors.
 */
function outsideTheScreen( page ) {
	return page.evaluate( ( width ) => {
		const found = [];
		for ( const element of document.querySelectorAll( 'header *' ) ) {
			if (
				element.closest( '.screen-reader-text' ) ||
				! element.checkVisibility( {
					opacityProperty: true,
					visibilityProperty: true,
				} )
			) {
				continue;
			}
			const box = element.getBoundingClientRect();
			if (
				box.width > 0 &&
				box.height > 0 &&
				( box.left < -0.5 || box.right > width + 0.5 )
			) {
				found.push(
					`${ element.tagName.toLowerCase() }.${ [
						...element.classList,
					].join(
						'.'
					) } (${ Math.round( box.left ) } to ${ Math.round(
						box.right
					) })`
				);
			}
		}
		return found;
	}, WIDTH );
}

/**
 * Expects a box to lie inside the screen's width.
 *
 * @param {{x: number, width: number}} box    Bounding box.
 * @param {string}                     what   What it is, for the message.
 * @param {number}                     screen The screen's width.
 */
function expectInside( box, what, screen = WIDTH ) {
	expect( box, what ).not.toBeNull();
	expect( box.x, `${ what } starts inside the screen` ).toBeGreaterThan(
		-0.5
	);
	expect(
		box.x + box.width,
		`${ what } ends inside the screen`
	).toBeLessThanOrEqual( screen + 0.5 );
}

/**
 * Expects the site title whole: inside the screen, its text not cut, and
 * not covered by the switcher.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectWholeTitle( page ) {
	const title = page.locator( 'header .wp-block-site-title' ).first();
	await expect( title ).toBeVisible();
	const box = await title.boundingBox();
	expectInside( box, 'The site title' );
	const cut = await title.evaluate( ( element ) =>
		[ element, ...element.querySelectorAll( '*' ) ].some(
			( part ) => part.scrollWidth > part.clientWidth + 1
		)
	);
	expect( cut, 'The site title is cut' ).toBe( false );
	const switcher = await page.locator( SWITCHER ).first().boundingBox();
	const apart =
		switcher.x >= box.x + box.width - 0.5 ||
		box.x >= switcher.x + switcher.width - 0.5;
	expect( apart, 'The switcher covers the site title' ).toBe( true );
}

/**
 * Expects every link of the switcher visible, inside the screen and
 * clickable (nothing covers it), and returns their boxes.
 *
 * @param {import('@playwright/test').Locator} links The links.
 * @param {number}                             count How many there are.
 * @return {Promise<Object[]>} Their boxes.
 */
async function expectClickable( links, count ) {
	await expect( links ).toHaveCount( count );
	const boxes = [];
	for ( let index = 0; index < count; index++ ) {
		const link = links.nth( index );
		const name = ( await link.textContent() ).trim();
		await expect( link, name ).toBeVisible();
		expectInside( await link.boundingBox(), `The link "${ name }"` );
		// A trial click waits until the link would get the click itself.
		await link.click( { trial: true, timeout: 5000 } );
		boxes.push( await link.boundingBox() );
	}
	return boxes;
}

test.describe.configure( { mode: 'serial' } );

test.afterAll( () => {
	headerStep( 'restore' );
} );

for ( const layout of [ 'list', 'links', 'dropdown' ] ) {
	test.describe( `the header switcher's ${ layout } layout`, () => {
		test.beforeAll( () => {
			expect( headerStep( 'switcher', layout ) ).toBe( layout );
		} );

		for ( const { language, direction } of PAGES ) {
			test( `stays inside the screen at 390 px (${ direction })`, async ( {
				page,
			} ) => {
				await page.setViewportSize( { width: WIDTH, height: 844 } );
				await page.goto(
					site( 'block' ).at(
						site( 'block' ).seed.switcher[ language ]
					)
				);
				await expect( page.locator( 'html' ) ).toHaveAttribute(
					'dir',
					direction
				);
				// As in Twenty Twenty-Five, the navigation is a menu button on a phone.
				await expect(
					page.locator(
						'header .wp-block-navigation__responsive-container-open'
					)
				).toBeVisible();

				const switcher = page.locator( SWITCHER ).first();
				await expect( switcher ).toHaveClass(
					new RegExp( `sitechorus-switcher--${ layout }\\b` )
				);
				expectInside( await switcher.boundingBox(), 'The switcher' );
				expect( await outsideTheScreen( page ) ).toEqual( [] );
				await expectWholeTitle( page );

				if ( 'dropdown' === layout ) {
					// Closed, it is one button; open, its list of the four languages stays inside the screen.
					const toggle = switcher.locator(
						'.sitechorus-switcher__toggle'
					);
					await expect( toggle ).toBeVisible();
					await toggle.click();
					const list = switcher.locator(
						'.sitechorus-switcher__list'
					);
					await expect( list ).toBeVisible();
					expectInside( await list.boundingBox(), 'The open list' );
					await expect(
						list.locator( '.sitechorus-switcher__item' )
					).toHaveCount( 4 );
					await expectClickable( list.locator( 'a' ), 3 );
					expect( await outsideTheScreen( page ) ).toEqual( [] );
					return;
				}

				// The list names all four languages (the current one without a link); the links layout only the other three.
				const items = switcher.locator( '.sitechorus-switcher__item' );
				await expect( items ).toHaveCount( 'list' === layout ? 4 : 3 );
				const boxes = await expectClickable(
					switcher.locator( 'a' ),
					3
				);
				// The list keeps the width of about two language names (9em) or
				// of the row, so it never squeezes into a narrow column of its
				// longest name beside the menu button.
				const room = await switcher.evaluate( ( element ) => {
					const list = element.querySelector(
						'.sitechorus-switcher__list'
					);
					const gap = parseFloat(
						window.getComputedStyle( list ).columnGap
					);
					const widths = [
						...element.querySelectorAll(
							'.sitechorus-switcher__item'
						),
					].map( ( item ) => item.getBoundingClientRect().width );
					const row = window.getComputedStyle(
						element.parentElement
					);
					return {
						width: element.getBoundingClientRect().width,
						least: Math.min(
							9 *
								parseFloat(
									window.getComputedStyle( element ).fontSize
								),
							element.parentElement.clientWidth -
								parseFloat( row.paddingLeft ) -
								parseFloat( row.paddingRight )
						),
						// Whether two neighbouring names fit on one line. The
						// Arabic name is set in the system's Arabic font, whose
						// width differs from one machine to the next.
						pairFits: widths.some(
							( width, index ) =>
								index > 0 &&
								widths[ index - 1 ] + gap + width <=
									list.getBoundingClientRect().width + 0.5
						),
					};
				} );
				expect( room.width ).toBeGreaterThanOrEqual( room.least - 0.5 );
				if ( room.pairFits ) {
					// Then at least two links share a row, so the links never
					// stand one per line.
					const rows = new Map();
					for ( const box of await items.evaluateAll( ( elements ) =>
						elements.map( ( element ) =>
							Math.round( element.getBoundingClientRect().top )
						)
					) ) {
						rows.set( box, ( rows.get( box ) || 0 ) + 1 );
					}
					expect(
						Math.max( ...rows.values() )
					).toBeGreaterThanOrEqual( 2 );
					expect( rows.size ).toBeLessThan( await items.count() );
				}
				expect( boxes.length ).toBe( 3 );
			} );
		}
	} );
}

/**
 * The header's rows (tools/lab/header-scenario.php row <shape>): what each
 * is, and the switcher's edge its open list starts from where the
 * switcher's place decides it (by width; none where it depends on how the
 * row came out).
 */
const WIDTHS = [ 390, 768, 1280 ];
const ROWS = [
	{
		shape: 'start-only',
		what: 'a left-aligned row that holds only the switcher',
		from: { 390: 'start', 768: 'start', 1280: 'start' },
	},
	{
		shape: 'start-after',
		what: 'a left-aligned row with a short text first',
		from: { 390: 'start', 768: 'start', 1280: 'start' },
	},
	{
		shape: 'end',
		what: 'a right-aligned row',
		from: { 390: 'end', 768: 'end', 1280: 'end' },
	},
	{
		shape: 'one-line',
		what: 'a space-between header on one line',
		from: { 390: 'end', 768: 'end', 1280: 'end' },
	},
	{
		// Wider, no menu button folds the navigation, so the row may stay on one line.
		shape: 'wrapping',
		what: 'a space-between header that wraps the switcher onto a line of its own on a phone',
		from: { 390: 'start' },
	},
	{
		shape: 'twenty-twenty-four',
		what: "a header built like Twenty Twenty-Four's",
		from: {},
		added: true,
	},
	{
		shape: 'twenty-twenty-four-short',
		what: "a header built like Twenty Twenty-Four's with a short title",
		from: {},
		added: true,
	},
	{
		shape: 'twenty-twenty-three',
		what: "a header built like Twenty Twenty-Three's",
		from: {},
		added: true,
	},
	{
		shape: 'twenty-twenty-five',
		what: "Twenty Twenty-Five's own header",
		from: {},
		added: true,
	},
];

/**
 * Opens the dropdown switcher in the header of a page.
 *
 * @param {import('@playwright/test').Page} page      Page.
 * @param {string}                          language  The page's language.
 * @param {string}                          direction Its direction.
 * @param {number}                          width     The screen's width.
 * @return {Promise<import('@playwright/test').Locator>} The open list.
 */
async function openDropdown( page, language, direction, width ) {
	await page.setViewportSize( { width, height: 844 } );
	await page.goto(
		site( 'block' ).at( site( 'block' ).seed.switcher[ language ] )
	);
	await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', direction );
	const switcher = page.locator( SWITCHER ).first();
	await expect( switcher ).toHaveClass( /sitechorus-switcher--dropdown\b/ );
	await switcher.locator( '.sitechorus-switcher__toggle' ).click();
	const list = switcher.locator( '.sitechorus-switcher__list' );
	await expect( list ).toBeVisible();
	await expect( list.locator( 'a' ) ).toHaveCount( 3 );
	return list;
}

/**
 * The language links the point at their centre does not reach: something
 * covers them there, or the centre lies outside the screen.
 *
 * @param {import('@playwright/test').Locator} list The open list.
 * @return {Promise<string[]>} Their names.
 */
function linksOutOfReach( list ) {
	return list.locator( 'a' ).evaluateAll( ( links ) =>
		links
			.filter( ( link ) => {
				const box = link.getBoundingClientRect();
				const hit = document.elementFromPoint(
					box.left + box.width / 2,
					box.top + box.height / 2
				);
				return ! hit || ! link.contains( hit );
			} )
			.map( ( link ) => link.textContent.trim() )
	);
}

/**
 * The switcher's edge the open list starts from: `start` when the list's
 * start edge is the switcher's, `end` when its end edge is, in the page's
 * direction.
 *
 * @param {import('@playwright/test').Page}    page      Page.
 * @param {import('@playwright/test').Locator} list      The open list.
 * @param {string}                             direction The page's direction.
 * @return {Promise<string>} `start`, `end` or what the boxes were.
 */
async function edgeOf( page, list, direction ) {
	const switcher = await page.locator( SWITCHER ).first().boundingBox();
	const box = await list.boundingBox();
	const left = Math.abs( box.x - switcher.x ) < 1;
	const right =
		Math.abs( box.x + box.width - ( switcher.x + switcher.width ) ) < 1;
	if ( left !== right ) {
		return left === ( 'ltr' === direction ) ? 'start' : 'end';
	}
	return `list ${ Math.round( box.x ) } to ${ Math.round(
		box.x + box.width
	) }, switcher ${ Math.round( switcher.x ) } to ${ Math.round(
		switcher.x + switcher.width
	) }`;
}

for ( const { shape, what, from, added } of ROWS ) {
	test.describe( `the dropdown in ${ what }`, () => {
		test.beforeAll( () => {
			expect( headerStep( 'row', shape ) ).toBe( shape );
		} );

		for ( const width of WIDTHS ) {
			for ( const { language, direction } of PAGES ) {
				test( `stays inside the screen at ${ width } px (${ direction })`, async ( {
					page,
				} ) => {
					const list = await openDropdown(
						page,
						language,
						direction,
						width
					);
					if ( added ) {
						// The switcher is where "Add to the header" puts it: right after the navigation, in its group.
						await expect(
							page.locator(
								'header .wp-block-navigation + .sitechorus-switcher'
							)
						).toHaveCount( 1 );
					}
					if ( 'wrapping' === shape && 390 === width ) {
						// The switcher sits on a line of its own, below the menu button.
						const button = await page
							.locator(
								'header .wp-block-navigation__responsive-container-open'
							)
							.boundingBox();
						const switcher = await page
							.locator( SWITCHER )
							.first()
							.boundingBox();
						expect( switcher.y ).toBeGreaterThanOrEqual(
							button.y + button.height
						);
					}
					if ( from[ width ] ) {
						expect( await edgeOf( page, list, direction ) ).toBe(
							from[ width ]
						);
					}
					expectInside(
						await list.boundingBox(),
						'The open list',
						width
					);
					expect( await linksOutOfReach( list ) ).toEqual( [] );
				} );
			}
		}
	} );
}

/**
 * The header's row on a computer: the switcher's names and the menu's links
 * by the line they are on, the widths and the text sizes.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<Object>} What was measured.
 */
function measureRow( page ) {
	return page.evaluate( ( selector ) => {
		const size = ( element ) => window.getComputedStyle( element ).fontSize;
		const box = ( element ) => element.getBoundingClientRect();
		const middle = ( element ) =>
			box( element ).top + box( element ).height / 2;
		const menu = document.querySelector( 'header .wp-block-navigation' );
		const links = [
			...menu.querySelectorAll(
				'.wp-block-navigation__container > .wp-block-navigation-item'
			),
		];
		const switcher = document.querySelector( selector );
		const list = switcher.querySelector( '.sitechorus-switcher__list' );
		const names = [ ...list.children ];
		const gap = parseFloat( window.getComputedStyle( list ).columnGap );
		const title = box(
			document.querySelector( 'header .wp-block-site-title' )
		);
		const group = box( switcher.parentElement );
		return {
			links: links.length,
			names: names.length,
			// How far apart the middles of the menu's links and of the names are.
			lines: [ ...links, ...names ].map( ( element ) =>
				Math.round(
					Math.abs( middle( element ) - middle( links[ 0 ] ) )
				)
			),
			// The room left in the row between the title and the menu's group.
			room: Math.max(
				group.left - title.right,
				title.left - group.right
			),
			// How much wider the switcher is than its names.
			spare:
				box( switcher ).width -
				names.reduce(
					( width, name ) => width + box( name ).width,
					gap * ( names.length - 1 )
				),
			sizes: [ size( menu ), size( switcher ) ],
		};
	}, SWITCHER );
}

for ( const { shape, theme } of [
	{ shape: 'twenty-twenty-five', theme: 'Twenty Twenty-Five' },
	{ shape: 'twenty-twenty-four', theme: 'Twenty Twenty-Four' },
	{ shape: 'twenty-twenty-three', theme: 'Twenty Twenty-Three' },
] ) {
	test.describe( `short language names in the header of ${ theme }`, () => {
		test.beforeAll( () => {
			expect( headerStep( 'row', shape, 'codes' ) ).toBe( shape );
		} );

		for ( const width of [ 1024, 1366 ] ) {
			for ( const { language, direction } of PAGES ) {
				test( `leave the menu on one line at ${ width } px (${ direction })`, async ( {
					page,
				} ) => {
					await page.setViewportSize( { width, height: 844 } );
					await page.goto(
						site( 'block' ).at(
							site( 'block' ).seed.switcher[ language ]
						)
					);
					await expect( page.locator( 'html' ) ).toHaveAttribute(
						'dir',
						direction
					);
					const row = await measureRow( page );
					expect( row.links ).toBe( 3 );
					expect( row.names ).toBe( 4 );
					expect( row.room, 'The row has room left' ).toBeGreaterThan(
						40
					);
					expect(
						Math.max( ...row.lines ),
						`One line: ${ row.lines.join( ', ' ) }`
					).toBeLessThanOrEqual( 3 );
					expect(
						Math.abs( row.spare ),
						'The switcher is as wide as its names'
					).toBeLessThan( 1 );
					expect( row.sizes[ 1 ] ).toBe( row.sizes[ 0 ] );
				} );
			}
		}
	} );
}

/**
 * Counts the layout shifts of the switcher's open list from now on: the
 * browser reports one when it painted the list in one place and then
 * somewhere else.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
function countListShifts( page ) {
	return page.evaluate( () => {
		window.sitechorusListShifts = 0;
		new window.PerformanceObserver( ( entries ) => {
			for ( const entry of entries.getEntries() ) {
				const ofList = entry.sources.some( ( source ) => {
					const node = source.node;
					const element =
						node && 1 === node.nodeType
							? node
							: node?.parentElement;
					return !! element?.closest( '.sitechorus-switcher__list' );
				} );
				window.sitechorusListShifts += ofList ? 1 : 0;
			}
		} ).observe( { type: 'layout-shift' } );
	} );
}

test.describe( 'the dropdown opening on a phone', () => {
	test.beforeAll( () => {
		expect( headerStep( 'row', 'twenty-twenty-four-short' ) ).toBe(
			'twenty-twenty-four-short'
		);
	} );

	for ( const { language, direction } of PAGES ) {
		for ( const how of [ 'click', 'Enter', 'ArrowDown' ] ) {
			test( `draws the list in its place at once when opened by ${ how } (${ direction })`, async ( {
				page,
			} ) => {
				await page.setViewportSize( { width: WIDTH, height: 844 } );
				await page.goto(
					site( 'block' ).at(
						site( 'block' ).seed.switcher[ language ]
					)
				);
				await expect( page.locator( 'html' ) ).toHaveAttribute(
					'dir',
					direction
				);
				const switcher = page.locator( SWITCHER ).first();
				await expect( switcher ).toHaveClass(
					/sitechorus-switcher--dropdown\b/
				);
				// Wider than the room on either side of the switcher, so the list has to move whatever the fonts: with some, a narrow list fits from right to left.
				await page.addStyleTag( {
					content:
						'header .sitechorus-switcher--dropdown .sitechorus-switcher__list { min-inline-size: 10rem; }',
				} );
				await countListShifts( page );

				const toggle = switcher.locator(
					'.sitechorus-switcher__toggle'
				);
				if ( 'click' === how ) {
					await toggle.click();
				} else {
					await toggle.focus();
					await page.keyboard.press( how );
				}
				const list = switcher.locator( '.sitechorus-switcher__list' );
				await expect( list ).toBeVisible();
				// Two frames and a little more, so a second paint would be reported.
				await page.evaluate(
					() =>
						new Promise( ( resolve ) =>
							window.requestAnimationFrame( () =>
								window.requestAnimationFrame( () =>
									setTimeout( resolve, 200 )
								)
							)
						)
				);

				// Where the stylesheet would put it, the list reaches past the screen, so the script opened it from the switcher's end edge.
				await expect( switcher ).toHaveAttribute(
					'data-sitechorus-open',
					'end'
				);
				expectInside( await list.boundingBox(), 'The open list' );
				expect(
					await page.evaluate( () => window.sitechorusListShifts ),
					'Layout shifts of the open list'
				).toBe( 0 );
			} );
		}
	}
} );

test.describe( 'the dropdown without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test.beforeAll( () => {
		expect( headerStep( 'row', 'twenty-twenty-four' ) ).toBe(
			'twenty-twenty-four'
		);
	} );

	for ( const { language, direction } of PAGES ) {
		test( `opens from the switcher's start edge at the end of a row that may wrap (${ direction })`, async ( {
			page,
		} ) => {
			// Wide enough that the navigation's group stays on the first line, at the row's end.
			const list = await openDropdown( page, language, direction, 1280 );
			await expect(
				page.locator(
					'header .wp-block-navigation + .sitechorus-switcher'
				)
			).not.toHaveAttribute( 'data-sitechorus-open' );
			expect( await edgeOf( page, list, direction ) ).toBe( 'start' );
		} );
	}
} );
