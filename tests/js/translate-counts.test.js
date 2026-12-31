/**
 * One count in the Translate dialog: the first sentence, the button, the
 * line that follows the run, its bar and its result name the same number,
 * what the run works on, also when images come along or some of what was
 * selected has nothing to translate.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { TranslateDialog, POLL_MS } from '../../assets/src/translate/dialog';
import {
	imagesSentence,
	leftAsIsSentence,
	primaryLabel,
	runningPhrase,
	runProgress,
	whatSentence,
} from '../../assets/src/translate/logic';

// The entry point starts itself on load; these tests render the component.
window.sitechorusTranslateStarted = true;
global.IS_REACT_ACT_ENVIRONMENT = true;

const DEEPL = {
	id: 'deepl',
	label: 'DeepL',
	ready: true,
	paid: true,
	runnable: true,
};

const CONFIG = {
	editions: {
		en: { name: 'English', live: true, rule: 'publish' },
		de: { name: 'German', live: true, rule: 'publish' },
	},
	main: 'fr',
	choices: { source: 'deepl', status: {} },
	directCopies: 20,
	canManage: true,
	urls: {
		job: '/wp-admin/admin.php?page=sitechorus-jobs&job=',
		editPost: '/wp-admin/post.php?action=edit&post=',
		editTerm: '/wp-admin/term.php',
	},
};

/**
 * An estimate as `POST /jobs/estimate` answers.
 *
 * @param {Object} more  Fields to change.
 * @param {Object} items Counts of the planned items to change.
 * @return {Object} Estimate.
 */
function estimate( more = {}, items = {} ) {
	return {
		id: '01JD5A7K3Q8R2M4N6P8S0T2V4W',
		words: 1200,
		characters: null,
		paid: true,
		unit: 'words',
		kept: 0,
		edited_by_hand: 0,
		existing: 0,
		posts: 0,
		terms: 0,
		strings: 0,
		media: 0,
		media_items: 0,
		post_types: {},
		taxonomies: {},
		items: {
			total: 0,
			create: 0,
			update: 0,
			skipped: 0,
			failed: 0,
			left_outdated: 0,
			kept_for_decision: 0,
			...items,
		},
		work_objects: 0,
		work_editions: 1,
		adapted_left_out: 0,
		sentence: '',
		...more,
	};
}

// Everything missing, with the images the posts use.
const WITH_IMAGES = estimate(
	{
		posts: 10,
		terms: 12,
		media: 2,
		media_items: 2,
		post_types: { post: 6, page: 4 },
		taxonomies: { category: 5, post_tag: 7 },
		work_objects: 22,
	},
	{ total: 24, create: 24 }
);

// Seven translated again; every part of one was edited by hand.
const AGAIN = estimate(
	{
		operation: 'again',
		posts: 7,
		post_types: { post: 5, page: 2 },
		existing: 7,
		edited_by_hand: 6,
		work_objects: 6,
		sentence: '6 items, about 1,200 words.',
	},
	{ total: 7, update: 6, skipped: 1 }
);

// Two posts checked in the list; one has its translation.
const ONE_OF_TWO = estimate(
	{ posts: 2, post_types: { post: 2 }, work_objects: 1 },
	{ total: 2, create: 1, skipped: 1 }
);

const two = {
	objects: [
		{ kind: 'post', id: 41 },
		{ kind: 'post', id: 42 },
	],
};

async function flush() {
	for ( let index = 0; index < 8; index++ ) {
		await act( async () => {
			await Promise.resolve();
		} );
	}
}

let container;
let root;

/**
 * Show the dialog.
 *
 * @param {Object}   request The dialog's request.
 * @param {Object}   answer  The estimate.
 * @param {Function} other   Answers the other calls.
 */
async function show( request, answer, other = () => null ) {
	apiFetch.respond( ( call ) => {
		if ( call.path === '/sitechorus/v1/sources' ) {
			return { items: [ DEEPL ] };
		}
		return call.path.startsWith( '/sitechorus/v1/jobs/estimate' )
			? answer
			: other( call );
	} );
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render(
			<TranslateDialog
				request={ request }
				config={ CONFIG }
				onClose={ jest.fn() }
			/>
		);
	} );
	await flush();
}

const text = ( selector ) =>
	container.querySelector( selector )?.textContent ?? null;

afterEach( () => {
	if ( root ) {
		act( () => root.unmount() );
		root = null;
	}
	if ( container ) {
		container.remove();
	}
	apiFetch.mockClear();
	jest.useRealTimers();
} );

describe( 'the rules', () => {
	test( 'images that come along are named beside the count while the run works', () => {
		const missing = { filter: { edition: 'de', status: 'missing' } };
		expect(
			whatSentence( { selection: missing }, 'German', WITH_IMAGES )
		).toBe( 'Everything missing in German: 22 items.' );
		expect( imagesSentence( WITH_IMAGES ) ).toBe(
			'Also the texts of 2 images they use.'
		);
		expect( primaryLabel( 'deepl', WITH_IMAGES ) ).toBe(
			'Translate 22 items'
		);
		expect( runningPhrase( WITH_IMAGES, 24 ) ).toBe(
			'22 items and 2 images'
		);
		// Twice as many image items in two languages are the same images.
		expect(
			runningPhrase(
				{ ...WITH_IMAGES, media_items: 4, work_editions: 2 },
				48
			)
		).toBe( '22 items and 2 images' );
		// An image that has all its texts is no work.
		expect( runningPhrase( { ...WITH_IMAGES, media_items: 1 }, 23 ) ).toBe(
			'22 items and 1 image'
		);
	} );

	test( 'what has nothing to translate is not counted, and a line of its own names it', () => {
		expect(
			whatSentence( { selection: two }, 'German', { ...AGAIN } )
		).toBe( '6 items into German.' );
		expect( primaryLabel( 'deepl', AGAIN, false, true ) ).toBe(
			'Translate 6 items again'
		);
		expect( runningPhrase( AGAIN, 7 ) ).toBe( '6 items' );
		expect( leftAsIsSentence( AGAIN ) ).toBe(
			'1 other item is left as it is.'
		);

		expect(
			whatSentence( { selection: two }, 'English', ONE_OF_TWO )
		).toBe( '1 post into English.' );
		expect( primaryLabel( 'deepl', ONE_OF_TWO ) ).toBe(
			'Translate 1 post'
		);
		expect( leftAsIsSentence( ONE_OF_TWO ) ).toBe(
			'1 other item is left as it is.'
		);

		// Theme and plugin texts, and images selected on their own.
		const texts = estimate(
			{ strings: 5, work_objects: 3 },
			{ total: 5, create: 3, skipped: 2 }
		);
		expect(
			whatSentence(
				{ selection: { strings: { ids: [ 1, 2, 3, 4, 5 ] } } },
				'German',
				texts
			)
		).toBe( '3 theme or plugin texts into German.' );
		expect( leftAsIsSentence( texts ) ).toBe(
			'2 other items are left as they are.'
		);
		expect(
			whatSentence(
				{
					selection: {
						objects: [
							{ kind: 'media', id: 12 },
							{ kind: 'media', id: 13 },
						],
					},
				},
				'German',
				estimate(
					{ media: 2, media_items: 1, work_objects: 1 },
					{ total: 2, create: 1, skipped: 1 }
				)
			)
		).toBe( '1 image into German.' );
	} );

	test( 'nothing is said about others when all, none or one thing was selected, or a person has them', () => {
		expect( leftAsIsSentence( null ) ).toBe( '' );
		expect( leftAsIsSentence( WITH_IMAGES ) ).toBe( '' );
		const none = estimate(
			{ posts: 2, post_types: { post: 2 } },
			{ total: 2, skipped: 2 }
		);
		expect( leftAsIsSentence( none ) ).toBe( '' );
		expect( whatSentence( { selection: two }, 'German', none ) ).toBe(
			'2 posts into German.'
		);
		expect(
			leftAsIsSentence( { ...ONE_OF_TWO, adapted_left_out: 1 } )
		).toBe( '' );
		// One page that is up to date, whose image has texts to fill.
		expect(
			leftAsIsSentence(
				estimate(
					{ posts: 1, media: 1, media_items: 1 },
					{ total: 2, create: 1, skipped: 1 }
				)
			)
		).toBe( '' );
	} );

	test( 'posts and images selected together are items', () => {
		const mixed = estimate(
			{
				posts: 2,
				post_types: { post: 2 },
				media: 1,
				media_items: 1,
				work_objects: 3,
			},
			{ total: 3, create: 3 }
		);
		expect( whatSentence( { selection: two }, 'German', mixed ) ).toBe(
			'3 items into German.'
		);
		expect( primaryLabel( 'deepl', mixed ) ).toBe( 'Translate 3 items' );
		expect( imagesSentence( mixed ) ).toBe( '' );
		expect( runningPhrase( mixed, 3 ) ).toBe( '3 items' );
	} );

	test( 'the progress counts what the run works on', () => {
		const progress = { done: 1, total: 7, failed: 0 };
		expect( runProgress( { progress, estimate: AGAIN } ) ).toEqual( {
			done: 0,
			total: 6,
			failed: 0,
		} );
		expect(
			runProgress( {
				progress: { done: 7, total: 7, failed: 2 },
				estimate: AGAIN,
			} )
		).toEqual( { done: 6, total: 6, failed: 2 } );
		// Stopped after three: the other three were not done.
		expect(
			runProgress( {
				progress: { done: 7, total: 7, failed: 0 },
				estimate: AGAIN,
				counts: { done: 3, skipped: 1, cancelled: 3 },
			} )
		).toEqual( { done: 3, total: 6, failed: 0 } );
		// A run without its estimate, or without work, keeps its numbers.
		expect( runProgress( { progress } ) ).toEqual( progress );
		expect(
			runProgress( {
				progress: { done: 2, total: 2, failed: 0 },
				estimate: estimate( {}, { total: 2, skipped: 2 } ),
			} )
		).toEqual( { done: 2, total: 2, failed: 0 } );
		expect( runProgress( null ) ).toEqual( {
			done: 0,
			total: 0,
			failed: 0,
		} );
	} );
} );

describe( 'the dialog', () => {
	test( 'a page edited fully by hand is left out of the sentence, the button, the progress and the result', async () => {
		jest.useFakeTimers();
		const title = 'Translate again: 6 items into German with DeepL';
		const run = {
			id: 'RUN1',
			title,
			editions: [ 'de' ],
			source: 'deepl',
			estimate: AGAIN,
		};
		let polls = 0;
		await show(
			{ selection: two, editions: [ 'de' ], again: true },
			AGAIN,
			( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					return {
						job: {
							...run,
							status: 'queued',
							summary: '0 of 6 done.',
							progress: { done: 1, total: 7, failed: 0 },
						},
					};
				}
				polls++;
				const items = Array.from( { length: 7 }, ( value, index ) => ( {
					id: `I${ index }`,
					object: { kind: 'post', id: 41 + index },
					title: `Post ${ index }`,
					action: index < 6 ? 'update' : 'none',
					// Its changes waited for a person before the run started.
					status: index < 6 ? 'done' : 'kept_for_decision',
				} ) );
				return polls < 2
					? {
							...run,
							status: 'running',
							summary: '2 of 6 done.',
							progress: { done: 3, total: 7, failed: 0 },
							items: items.filter(
								( item, index ) => index < 2 || index === 6
							),
						}
					: {
							...run,
							status: 'done',
							summary: '6 of 6 done.',
							progress: { done: 7, total: 7, failed: 0 },
							items,
						};
			}
		);

		expect( text( '.sc-translate-what' ) ).toBe( '6 items into German.' );
		expect( text( '[data-sitechorus-left-as-is]' ) ).toBe(
			'1 other item is left as it is.'
		);
		expect( text( '.sc-translate-estimate' ) ).toContain(
			'6 items, about 1,200 words.'
		);
		const button = container.querySelector( 'button.is-primary' );
		expect( button.textContent ).toBe( 'Translate 6 items again' );

		await act( async () => {
			button.click();
		} );
		await flush();
		const lines = () =>
			container.querySelectorAll( '.sc-translate-lines li' ).length;
		const bar = () => container.querySelector( '[role="progressbar"]' );
		const next = async () => {
			await act( async () => {
				jest.advanceTimersByTime( POLL_MS );
			} );
			await flush();
		};

		// The page left as it is counts as ended from the start, but not here.
		expect( container.textContent ).toContain(
			'Translating 6 items into German. 0 of 6 done.'
		);

		await next();
		expect( container.textContent ).toContain(
			'Translating 6 items into German. 2 of 6 done.'
		);
		expect( bar().getAttribute( 'aria-valuenow' ) ).toBe( '2' );
		expect( bar().getAttribute( 'aria-valuemax' ) ).toBe( '6' );
		expect( bar().querySelector( 'i' ).style.width ).toBe( '33%' );
		expect( lines() ).toBe( 2 );

		await next();
		expect( container.textContent ).toContain( `${ title }: 6 of 6 done.` );
		expect( bar().querySelector( 'i' ).style.width ).toBe( '100%' );
		expect( lines() ).toBe( 6 );
	} );
} );
