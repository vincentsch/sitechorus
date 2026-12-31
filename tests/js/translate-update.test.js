/**
 * The Translate dialog for an update: it speaks of the translation that
 * exists, not of copies, new translations or new posts, and asks for no
 * source when none of the texts changed.
 */
import {
	isUpdate,
	needsNoSource,
	runningSentence,
	sentLine,
	sourceHelp,
	whatSentence,
} from '../../assets/src/translate/logic';
import { rowActions } from '../../assets/src/editor/logic';

const ONE = { objects: [ { kind: 'post', id: 12 } ] };

/**
 * An estimate with one post.
 *
 * @param {Object} items Counts of the planned items.
 * @param {Object} more  Fields to change.
 * @return {Object} Estimate.
 */
function estimate( items, more = {} ) {
	return {
		posts: 1,
		terms: 0,
		strings: 0,
		media: 0,
		media_items: 0,
		existing: 1,
		segments: 2,
		reused: null,
		post_types: { post: 1 },
		taxonomies: {},
		items: { create: 0, update: 0, copy: 0, nothing: 0, ...items },
		...more,
	};
}

describe( 'what counts as an update', () => {
	test( 'a run that only updates does', () => {
		expect( isUpdate( estimate( { update: 1 } ) ) ).toBe( true );
	} );

	test( 'a version with nothing to do does, also by hand', () => {
		expect( isUpdate( estimate( { nothing: 1 } ) ) ).toBe( true );
	} );

	test( 'a new translation does not, also beside an update', () => {
		expect( isUpdate( estimate( { create: 1 }, { existing: 0 } ) ) ).toBe(
			false
		);
		expect( isUpdate( estimate( { create: 1, update: 1 } ) ) ).toBe(
			false
		);
		expect( isUpdate( null ) ).toBe( false );
	} );

	test( 'an image that comes along is no new translation', () => {
		expect(
			isUpdate( estimate( { create: 1, update: 1 }, { media_items: 1 } ) )
		).toBe( true );
	} );

	test( 'the images of posts that are up to date alone are none', () => {
		expect(
			isUpdate(
				estimate( { create: 2, nothing: 2 }, { media_items: 2 } )
			)
		).toBe( false );
	} );
} );

describe( 'an update without a new text', () => {
	test( 'needs no source', () => {
		expect(
			needsNoSource( estimate( { update: 1 }, { segments: 0 } ) )
		).toBe( true );
	} );

	test( 'needs one when a text changed or an earlier run has it', () => {
		expect( needsNoSource( estimate( { update: 1 } ) ) ).toBe( false );
		expect(
			needsNoSource(
				estimate(
					{ update: 1 },
					{ segments: 0, reused: { sentence: 'Free.' } }
				)
			)
		).toBe( false );
		expect(
			needsNoSource( estimate( { nothing: 1 }, { segments: 0 } ) )
		).toBe( false );
	} );

	test( 'needs one when the chosen one leaves something outdated', () => {
		expect(
			needsNoSource(
				estimate( { update: 1, left_outdated: 1 }, { segments: 0 } )
			)
		).toBe( false );
	} );
} );

describe( 'the words of an update', () => {
	test( 'the first sentence says in which language', () => {
		const request = { selection: ONE, title: 'Beans' };
		const update = estimate( { update: 1 } );
		expect( whatSentence( request, 'German', update, true ) ).toBe(
			'"Beans" in German.'
		);
		expect( whatSentence( request, 'German', update ) ).toBe(
			'"Beans" into German.'
		);
	} );

	test( 'by hand makes no copy', () => {
		const manual = { id: 'manual', label: 'By hand' };
		expect( sourceHelp( manual, 'German', true, true ) ).toBe(
			'You change the texts in German yourself, in the editor or side by side.'
		);
		expect( sourceHelp( manual, 'German', true ) ).toContain(
			'Copies the originals'
		);
	} );

	test( 'the footer names the button', () => {
		expect( sentLine( 'deepl', true ) ).toContain(
			'until you click Update.'
		);
		expect( sentLine( 'unspar', true ) ).toContain(
			'until you click Update.'
		);
		expect( sentLine( 'deepl' ) ).toContain( 'until you click Translate.' );
	} );

	test( 'the run says that it updates', () => {
		const progress = { done: 1, total: 2 };
		expect( runningSentence( '2 posts', 'German', progress, true ) ).toBe(
			'Updating 2 posts in German. 1 of 2 done.'
		);
		expect( runningSentence( '2 posts', 'German', progress, false ) ).toBe(
			'Translating 2 posts into German. 1 of 2 done.'
		);
	} );
} );

describe( 'the editor opens it as an update', () => {
	const of = ( status, id ) =>
		rowActions(
			status,
			{ id, status },
			{ edition: 'de', originalId: 41, urls: {} },
			{ name: 'German' }
		).action;

	test( 'for an outdated version, not for a missing one', () => {
		expect( of( 'outdated', 77 ) ).toMatchObject( {
			translate: true,
			update: true,
			label: 'Update…',
		} );
		expect( of( 'missing', null ) ).toMatchObject( { translate: true } );
		expect( of( 'missing', null ).update ).toBeUndefined();
	} );
} );
