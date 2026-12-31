/**
 * The Translate dialog's "Then" section about new pages and posts: the
 * sentence of each language that translates them by itself, and "Also
 * translate new pages and posts automatically", which turns the setting
 * on with the run's source once the run started.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { TranslateDialog } from '../../assets/src/translate/dialog';
import {
	autoTranslateLines,
	autoTranslateOffer,
} from '../../assets/src/translate/logic';

// The entry point starts itself on load; these tests render the component.
window.sitechorusTranslateStarted = true;
global.IS_REACT_ACT_ENVIRONMENT = true;

const ON_FRENCH =
	'New pages and posts in German are translated into French with UnSpar a few minutes after they are published.';
const ON_ENGLISH =
	'New pages and posts in German are translated into English with WordPress AI a few minutes after they are published.';
const OFF_ENGLISH =
	'New pages and posts in German are not translated into English automatically.';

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
		de: {
			name: 'German',
			live: true,
			rule: 'publish',
			autoTranslate: {
				on: false,
				source: null,
				sentence: null,
			},
		},
		en: {
			name: 'English',
			live: false,
			rule: 'publish',
			autoTranslate: {
				on: false,
				source: null,
				sentence: OFF_ENGLISH,
			},
		},
		fr: {
			name: 'French',
			live: true,
			rule: 'publish',
			autoTranslate: {
				on: true,
				source: 'unspar',
				sentence: ON_FRENCH,
			},
		},
	},
	main: 'de',
	mainName: 'German',
	canAutoTranslate: true,
	choices: { source: 'wordpress-ai', status: {} },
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

const REQUEST = {
	selection: { filter: { status: 'missing' } },
	editions: [ 'en', 'fr' ],
};

const ESTIMATE = {
	id: null,
	words: 980,
	segments: 31,
	cost: null,
	unit: 'words',
	paid: false,
	kept: 0,
	posts: 3,
	post_types: { post: 3 },
	terms: 0,
	items: { total: 6, create: 6, update: 0 },
	work_objects: 3,
	work_editions: 2,
	sentence: '3 posts, about 980 words.',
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
 * Show the dialog with the answers of the API: the sources, the estimate,
 * the start and the changes of a language.
 *
 * @param {Object}   config  Configuration.
 * @param {Function} editing Answers `PATCH /editions/{id}`, or throws.
 * @return {Object[]} The requests sent besides the sources and estimates.
 */
async function show( config = CONFIG, editing = () => ( { changed: true } ) ) {
	const calls = [];
	apiFetch.respond( ( call ) => {
		if ( call.path === '/sitechorus/v1/sources' ) {
			return { items: [ MANUAL, AI ] };
		}
		if ( call.path.startsWith( '/sitechorus/v1/jobs/estimate' ) ) {
			return ESTIMATE;
		}
		calls.push( call );
		if ( call.path === '/sitechorus/v1/jobs' ) {
			return {
				job: {
					id: 'RUN1',
					status: 'queued',
					title: '3 posts into English and French with WordPress AI',
					progress: { done: 0, total: 6 },
				},
			};
		}
		if ( call.path.startsWith( '/sitechorus/v1/editions/' ) ) {
			return editing( call );
		}
		throw new Error( `Unexpected ${ call.path }` );
	} );
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render(
			<TranslateDialog
				request={ REQUEST }
				config={ config }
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

function checkbox() {
	return container.querySelector( '#sitechorus-dialog-auto-translate-new' );
}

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
	const editions = [
		{ id: 'en', ...CONFIG.editions.en },
		{ id: 'fr', ...CONFIG.editions.fr },
		{
			id: 'es',
			name: 'Spanish',
			autoTranslate: { on: false, source: null, sentence: '' },
		},
		{ id: 'de', ...CONFIG.editions.de },
	];

	test( 'each language that translates new pages and posts by itself gets its own sentence', () => {
		expect( autoTranslateLines( editions, 'de' ) ).toEqual( [ ON_FRENCH ] );
		expect(
			autoTranslateLines( [ { id: 'en', name: 'English' } ], 'de' )
		).toEqual( [] );
	} );

	test( 'the checkbox offers the other languages besides the main one in one sentence', () => {
		expect(
			autoTranslateOffer( editions, CONFIG, 'WordPress AI' )
		).toEqual( {
			editions: [ 'en', 'es' ],
			help: 'From now on, new pages and posts in German are translated into English and Spanish with WordPress AI a few minutes after they are published. Their translations are published like their originals. These runs start without asking you to confirm the estimate, and count against the monthly cap.',
		} );
		expect(
			autoTranslateOffer(
				editions,
				{ ...CONFIG, canAutoTranslate: false },
				'WordPress AI'
			)
		).toBeNull();
		expect(
			autoTranslateOffer(
				[ editions[ 1 ], editions[ 3 ] ],
				CONFIG,
				'UnSpar'
			)
		).toBeNull();
	} );
} );

describe( 'the dialog', () => {
	test( 'shows the sentence of a language that has it on and offers the checkbox for the others, unticked', async () => {
		await show();

		const lines = Array.from(
			container.querySelectorAll(
				'[data-sitechorus-auto-translate-line]'
			)
		).map( ( line ) => line.textContent );
		expect( lines ).toEqual( [ ON_FRENCH ] );
		expect( checkbox() ).not.toBeNull();
		expect( checkbox().checked ).toBe( false );
		expect(
			container.querySelector(
				'#sitechorus-dialog-auto-translate-new-help'
			).textContent
		).toBe(
			'From now on, new pages and posts in German are translated into English with WordPress AI a few minutes after they are published. Their translations are published like their originals. These runs start without asking you to confirm the estimate, and count against the monthly cap.'
		);
	} );

	test( "ticked, the setting is turned on with the run's source after the run started", async () => {
		const calls = await show();

		await click( checkbox() );
		await click( container.querySelector( 'button.is-primary' ) );

		expect(
			calls.map( ( call ) => `${ call.method } ${ call.path }` )
		).toEqual( [
			'POST /sitechorus/v1/jobs',
			'PATCH /sitechorus/v1/editions/en',
		] );
		expect( calls[ 1 ].data ).toEqual( {
			auto_translate_new: 'wordpress-ai',
		} );
		expect(
			container.querySelector(
				'[data-sitechorus-auto-translate-refusal]'
			)
		).toBeNull();
	} );

	test( 'a later dialog on the same page states the setting it turned on and does not offer it again', async () => {
		// The page does not reload after a run sent to the background, nor in the block editor.
		const config = JSON.parse( JSON.stringify( CONFIG ) );
		await show( config, ( call ) => ( {
			changed: true,
			edition: {
				id: 'en',
				auto_translate_new: {
					on: true,
					source: call.data.auto_translate_new,
					by: { id: 1, name: 'Lena Hartmann' },
					since: '2026-11-23T10:00:00Z',
					sentence: ON_ENGLISH,
				},
			},
		} ) );

		await click( checkbox() );
		await click( container.querySelector( 'button.is-primary' ) );
		expect( config.editions.en.autoTranslate ).toEqual( {
			on: true,
			source: 'wordpress-ai',
			sentence: ON_ENGLISH,
		} );

		act( () => root.unmount() );
		container.remove();
		await show( config );

		const lines = Array.from(
			container.querySelectorAll(
				'[data-sitechorus-auto-translate-line]'
			)
		).map( ( line ) => line.textContent );
		expect( lines ).toEqual( [ ON_ENGLISH, ON_FRENCH ] );
		expect( checkbox() ).toBeNull();
	} );

	test( 'unticked, no language changes', async () => {
		const calls = await show();

		await click( container.querySelector( 'button.is-primary' ) );

		expect(
			calls.map( ( call ) => `${ call.method } ${ call.path }` )
		).toEqual( [ 'POST /sitechorus/v1/jobs' ] );
	} );

	test( 'a refused change shows one notice and the run goes on', async () => {
		const config = {
			...CONFIG,
			editions: {
				...CONFIG.editions,
				fr: {
					...CONFIG.editions.fr,
					autoTranslate: { on: false, source: null, sentence: '' },
				},
			},
		};
		const calls = await show( config, () => {
			throw {
				code: 'sitechorus_forbidden',
				message:
					'You can turn on automatic translation only if you may start translation runs yourself.',
				data: { status: 403 },
			};
		} );

		await click( checkbox() );
		await click( container.querySelector( 'button.is-primary' ) );

		expect(
			calls.map( ( call ) => `${ call.method } ${ call.path }` )
		).toEqual( [
			'POST /sitechorus/v1/jobs',
			'PATCH /sitechorus/v1/editions/en',
			'PATCH /sitechorus/v1/editions/fr',
		] );
		const notices = container.querySelectorAll(
			'[data-sitechorus-auto-translate-refusal]'
		);
		expect( notices ).toHaveLength( 1 );
		expect( notices[ 0 ].textContent ).toBe(
			'You can turn on automatic translation only if you may start translation runs yourself.'
		);
		expect( container.textContent ).toContain(
			'Translating 3 posts into English and French. 0 of 6 done.'
		);
	} );

	test( 'people who may not change languages, and By hand, get no checkbox', async () => {
		await show( { ...CONFIG, canAutoTranslate: false } );
		expect( checkbox() ).toBeNull();
		expect(
			container.querySelectorAll(
				'[data-sitechorus-auto-translate-line]'
			)
		).toHaveLength( 1 );

		act( () => root.unmount() );
		container.remove();
		await show( { ...CONFIG, choices: { source: 'manual', status: {} } } );
		expect( checkbox() ).toBeNull();
		expect(
			container.querySelectorAll(
				'[data-sitechorus-auto-translate-line]'
			)
		).toHaveLength( 0 );
	} );
} );
