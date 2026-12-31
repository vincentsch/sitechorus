/**
 * Translate again in the Translate dialog: "Translate again" once the
 * estimate finds versions that exist (or when the dialog opens with it),
 * "Also translate parts edited by hand again" once it is ticked, By hand
 * greyed, the primary button and the "Then" lines of an update, and no
 * checkboxes for a retry, which keeps the operation of its run.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { TranslateDialog } from '../../assets/src/translate/dialog';
import {
	againThenLines,
	canTranslateAgain,
	forAgain,
	handEditsSentence,
	primaryLabel,
	resumeOptions,
	resumeRequest,
	sourceHelp,
	sourceLink,
	unsparEstimate,
} from '../../assets/src/translate/logic';

// The entry point starts itself on load; these tests render the component.
window.sitechorusTranslateStarted = true;
global.IS_REACT_ACT_ENVIRONMENT = true;

const AI = {
	id: 'wordpress-ai',
	label: 'WordPress AI',
	ready: true,
	paid: true,
	runnable: true,
};
const MANUAL = {
	id: 'manual',
	label: 'By hand',
	ready: true,
	paid: false,
	runnable: true,
};

const CONFIG = {
	editions: {
		en: { name: 'English', live: true, rule: 'publish' },
		fr: { name: 'French', live: true, rule: 'draft' },
	},
	main: 'de',
	mainName: 'German',
	choices: { source: 'manual', status: {} },
	directCopies: 20,
	canManage: true,
	urls: {
		jobs: '/wp-admin/admin.php?page=sitechorus-jobs',
		job: '/wp-admin/admin.php?page=sitechorus-jobs&job=',
		translations: '/wp-admin/admin.php?page=sitechorus-translations',
		settings: '/wp-admin/admin.php?page=sitechorus-settings',
		aiSettings: '',
		editPost: '/wp-admin/post.php?action=edit&post=',
		editTerm: '/wp-admin/term.php',
	},
};

const UPDATE = {
	id: 'EST1',
	words: 9800,
	segments: 310,
	cost: null,
	unit: 'words',
	paid: true,
	kept: 0,
	edited_by_hand: 0,
	existing: 3,
	posts: 3,
	post_types: { page: 3 },
	terms: 0,
	items: { total: 3, create: 0, update: 0, skipped: 3 },
	work_objects: 0,
	work_editions: 0,
	sentence: '3 pages, about 9,800 words.',
	operation: 'run',
	include_edited: false,
};

const AGAIN = {
	...UPDATE,
	edited_by_hand: 12,
	items: { total: 3, create: 0, update: 3 },
	work_objects: 3,
	work_editions: 1,
	sentence:
		'3 pages, about 9,800 words. Runs with your key; WordPress AI does not report a price. 12 parts you edited by hand stay as they are.',
	operation: 'again',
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
 * Show the dialog with the answers of the API.
 *
 * @param {Object} request The dialog's request.
 * @return {Object[]} The estimates and starts sent.
 */
async function show( request ) {
	const calls = [];
	apiFetch.respond( ( call ) => {
		if ( call.path === '/sitechorus/v1/sources' ) {
			return { items: [ MANUAL, AI ] };
		}
		calls.push( call );
		if ( call.path.startsWith( '/sitechorus/v1/jobs/estimate' ) ) {
			return call.data.again ? AGAIN : UPDATE;
		}
		if ( call.path === '/sitechorus/v1/jobs' ) {
			return {
				job: {
					id: 'RUN1',
					status: 'queued',
					operation: 'again',
					title: 'Translate again: 3 posts into English with WordPress AI',
					progress: { done: 0, total: 3 },
				},
			};
		}
		throw new Error( `Unexpected ${ call.path }` );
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
	return calls;
}

async function click( element ) {
	await act( async () => {
		element.click();
	} );
	await flush();
}

const again = () => container.querySelector( '#sitechorus-dialog-again' );
const included = () =>
	container.querySelector( '#sitechorus-dialog-include-edited' );
const estimates = ( calls ) =>
	calls.filter( ( call ) =>
		call.path.startsWith( '/sitechorus/v1/jobs/estimate' )
	);

beforeEach( () => {
	jest.useFakeTimers();
} );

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
	test( 'translate again works on pages and posts, never on a retry, a part, texts or images', () => {
		expect(
			canTranslateAgain( { objects: [ { kind: 'post', id: 4 } ] } )
		).toBe( true );
		expect(
			canTranslateAgain( { filter: { edition: 'en', status: 'any' } } )
		).toBe( true );
		expect( canTranslateAgain( { job_items_failed_of: 'RUN0' } ) ).toBe(
			false
		);
		expect(
			canTranslateAgain( {
				take: { id: 4, edition: 'en', key: 'blocks/0/p' },
			} )
		).toBe( false );
		expect( canTranslateAgain( { strings: { ids: [ 1 ] } } ) ).toBe(
			false
		);
		expect( canTranslateAgain( { media: { ids: [ 9 ] } } ) ).toBe( false );
		expect(
			canTranslateAgain( {
				objects: [
					{ kind: 'post', id: 4 },
					{ kind: 'media', id: 9 },
				],
			} )
		).toBe( false );
	} );

	test( 'By hand is greyed with a sentence naming the sources that can, the others stay', () => {
		const [ manual, ai ] = forAgain( [ MANUAL, AI ] );

		expect( manual.ready ).toBe( false );
		expect( sourceHelp( manual, 'English' ) ).toBe(
			'Translating again needs WordPress AI.'
		);
		expect( sourceLink( manual, CONFIG.urls ) ).toBeNull();
		expect( ai ).toBe( AI );

		const [ withThree ] = forAgain( [
			MANUAL,
			AI,
			{ ...AI, id: 'deepl', label: 'DeepL' },
			{ ...AI, id: 'unspar', label: 'UnSpar' },
		] );
		expect( sourceHelp( withThree, 'English' ) ).toBe(
			'Translating again needs WordPress AI, DeepL or UnSpar.'
		);
		expect( sourceHelp( forAgain( [ MANUAL ] )[ 0 ], 'English' ) ).toBe(
			'Translating again needs a source that translates.'
		);
	} );

	test( 'the button names the pages, and nothing to send gives no button', () => {
		expect( primaryLabel( 'wordpress-ai', AGAIN, false, true ) ).toBe(
			'Translate 3 pages again'
		);
		expect(
			primaryLabel(
				'wordpress-ai',
				{
					...AGAIN,
					posts: 1,
					post_types: { page: 1 },
					items: { update: 1 },
					work_objects: 1,
				},
				false,
				true
			)
		).toBe( 'Translate 1 page again' );
		expect(
			primaryLabel( 'wordpress-ai', UPDATE, false, true )
		).toBeNull();
	} );

	test( 'the Then lines follow the update rule of each language', () => {
		expect(
			againThenLines( [
				{ name: 'English', rule: 'publish' },
				{ name: 'French', rule: 'draft' },
			] )
		).toEqual( [
			'The pages keep their addresses.',
			'Updates in English are published right away.',
			'Updates in French are saved as drafts for you to apply.',
		] );
	} );

	test( "UnSpar's line says what happens to the parts edited by hand", () => {
		const estimate = {
			...AGAIN,
			cost: 4,
			available: 25,
			source_words: 9812,
			quality: 'economy',
		};

		expect( handEditsSentence( estimate ) ).toBe(
			'12 parts you edited by hand stay as they are.'
		);
		expect(
			handEditsSentence( { ...estimate, include_edited: true } )
		).toBe( '12 parts you edited by hand are translated again too.' );
		expect( handEditsSentence( { ...estimate, edited_by_hand: 1 } ) ).toBe(
			'1 part you edited by hand stays as it is.'
		);
		expect( handEditsSentence( { ...estimate, operation: 'run' } ) ).toBe(
			''
		);
		expect( unsparEstimate( estimate ).marked ).toContain(
			'Economy quality (one pass). 12 parts you edited by hand stay as they are.'
		);
		expect(
			unsparEstimate( { ...estimate, operation: 'run' } ).marked
		).not.toContain( 'edited by hand' );
	} );

	test( 'a dialog that reopens after connecting UnSpar keeps translating again', () => {
		const options = resumeOptions(
			{ editions: [ 'en' ] },
			'',
			'economy',
			true,
			true
		);

		expect( options ).toEqual( {
			editions: [ 'en' ],
			source: 'unspar',
			quality: 'economy',
			again: true,
			include_edited: true,
		} );
		expect(
			resumeOptions( { editions: [ 'en' ] }, 'publish', 'economy' )
		).not.toHaveProperty( 'again' );

		const request = resumeRequest( {
			resume: {
				selection: { objects: [ { kind: 'post', id: 4 } ] },
				editions: [ 'en' ],
				options,
			},
		} );
		expect( request.again ).toBe( true );
		expect( request.include_edited ).toBe( true );
	} );
} );

describe( 'the dialog', () => {
	test( 'an estimate that finds versions offers "Translate again", which estimates again with it', async () => {
		const calls = await show( {
			selection: { objects: [ { kind: 'post', id: 4 } ] },
			editions: [ 'en' ],
		} );

		expect( again() ).not.toBeNull();
		expect( again().checked ).toBe( false );
		expect( included() ).toBeNull();
		expect( container.textContent ).toContain(
			"Translate the versions that already exist again, every part, with today's notes and glossary."
		);

		await click( again() );

		const sent = estimates( calls );
		expect( sent[ sent.length - 1 ].data ).toMatchObject( {
			again: true,
			include_edited: false,
		} );
		expect( sent[ sent.length - 1 ].data ).not.toHaveProperty( 'status' );
		expect( included() ).not.toBeNull();
		expect( container.textContent ).toContain(
			'Parts you changed in a translation stay as they are unless you tick this.'
		);
		expect( container.textContent ).toContain(
			'12 parts you edited by hand stay as they are.'
		);
		expect( container.textContent ).toContain(
			'The pages keep their addresses.'
		);
		expect( container.textContent ).toContain( 'Translate 3 pages again' );

		// By hand is greyed, and the dialog moved on from it.
		const manual = container.querySelector(
			'#sitechorus-dialog-source-manual'
		);
		expect( manual.disabled ).toBe( true );
		expect( container.textContent ).toContain(
			'Translating again needs WordPress AI.'
		);
		expect(
			container.querySelector( '#sitechorus-dialog-source-wordpress-ai' )
				.checked
		).toBe( true );

		await click( included() );
		expect( estimates( calls ).pop().data ).toMatchObject( {
			again: true,
			include_edited: true,
		} );

		// Unticking "Translate again" unticks the parts edited by hand too.
		await click( again() );
		expect( included() ).toBeNull();
		expect( estimates( calls ).pop().data ).not.toHaveProperty( 'again' );
	} );

	test( 'a dialog opened to translate again has it ticked and starts with it', async () => {
		const calls = await show( {
			selection: { filter: { edition: 'en', status: 'any' } },
			editions: [ 'en' ],
			again: true,
		} );

		expect( again().checked ).toBe( true );
		expect( estimates( calls )[ 0 ].data ).toMatchObject( {
			again: true,
			include_edited: false,
		} );

		const start = Array.from( container.querySelectorAll( 'button' ) ).find(
			( button ) => button.textContent === 'Translate 3 pages again'
		);
		expect( start ).toBeDefined();
		await click( start );

		const started = calls.find(
			( call ) => call.path === '/sitechorus/v1/jobs'
		);
		expect( started.data ).toMatchObject( {
			again: true,
			include_edited: false,
			confirm_estimate: 'EST1',
		} );
	} );

	test( "a retry shows no checkbox, because it keeps its run's operation", async () => {
		const calls = await show( {
			selection: { job_items_failed_of: 'RUN0' },
			editions: [ 'en' ],
			again: true,
		} );

		expect( again() ).toBeNull();
		expect( included() ).toBeNull();
		expect( estimates( calls )[ 0 ].data ).not.toHaveProperty( 'again' );
	} );
} );
