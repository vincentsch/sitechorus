/**
 * Needs attention on the Overview leads with real problems (`ux.md` 5.1):
 * on the block lab with automatic updates that stopped, a decision, an
 * outdated page and translations not checked yet in German and Arabic, the
 * rows come in that order, the stopped updates and the decision in the red
 * tone, and the languages not checked yet share one row. The lab's
 * translator looks, since people who manage SiteChorus see the setup
 * checklist there while a language is hidden. The posts, the problem, the
 * setting and the person the updates ran for are taken back at the end.
 */
const { test, expect } = require( '@playwright/test' );
const {
	attentionScenario,
	clearAttention,
	expectAccessibleAdmin,
	holdRuns,
	labWp,
	logIn,
	site,
} = require( './support' );

test.describe.configure( { timeout: 300_000 } );

test( 'Needs attention puts stopped automation and decisions first in red, and folds the languages not checked yet into one row', async ( {
	page,
} ) => {
	holdRuns( 'block', true );
	clearAttention( 'block' );
	const people = () =>
		labWp( 'block', [ 'user', 'list', '--format=count' ] ).trim();
	const before = people();
	const undo = attentionScenario();

	try {
		await logIn( page, 'block', 'translator' );
		await page.goto(
			site( 'block' ).at( '/wp-admin/admin.php?page=sitechorus' )
		);
		const rows = page.locator(
			'section[aria-labelledby="sitechorus-attention-title"] .sc-attention-list > li'
		);
		await expect( rows.first() ).toBeVisible();
		const seen = await rows.evaluateAll( ( items ) =>
			items.map( ( item ) => ( {
				kind: item.querySelector( '.sc-list-meta' ).textContent.trim(),
				sentence: item
					.querySelector( '.sc-list-title' )
					.textContent.trim(),
				bad: item.classList.contains( 'sc-attention--bad' ),
			} ) )
		);
		const at = ( kind ) => seen.findIndex( ( row ) => row.kind === kind );
		const order = [
			'Automatic updates stopped',
			'Needs a decision',
			'Outdated',
			'Not checked yet',
		].map( at );

		expect(
			order.every( ( index ) => index >= 0 ),
			JSON.stringify( seen )
		).toBe( true );
		expect( [ ...order ].sort( ( a, b ) => a - b ) ).toEqual( order );
		expect( seen[ order[ 0 ] ].sentence ).toBe(
			'Automatic updates with WordPress AI stopped because Kim Berger can no longer start translation runs. Turn them on again in Translation sources.'
		);
		expect( seen[ order[ 0 ] ].bad ).toBe( true );
		expect( seen[ order[ 1 ] ].bad ).toBe( true );
		expect( seen[ order[ 2 ] ].bad ).toBe( false );
		expect( seen[ order[ 3 ] ].bad ).toBe( false );

		// One row for every language not checked yet.
		const unchecked = seen.filter(
			( row ) => row.kind === 'Not checked yet'
		);
		expect( unchecked ).toHaveLength( 1 );
		expect( unchecked[ 0 ].sentence ).toMatch(
			/^\d+ translations? in .*German.* are not checked yet\.$/
		);
		expect( unchecked[ 0 ].sentence ).toMatch( /Arabic/ );
		await expectAccessibleAdmin( page );
	} finally {
		undo();
		holdRuns( 'block', false );
	}

	// Taking it back leaves no person behind on the lab.
	expect( people() ).toBe( before );
} );
