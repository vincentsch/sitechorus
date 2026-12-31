/**
 * DeepL in the Translate dialog: its card ready, without a key and with a
 * key DeepL refused (for someone who manages SiteChorus and for someone who
 * may only translate), its estimate line with what is left on the plan, the
 * amber warning when a run needs more characters than are left, and the
 * footer line about what is sent.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { TranslateDialog } from '../../assets/src/translate/dialog';
import {
	deeplHelp,
	orderSources,
	overAllowance,
	sentLine,
	sourceHelp,
	sourceLink,
} from '../../assets/src/translate/logic';

// The entry point starts itself on load; these tests render the component.
window.sitechorusTranslateStarted = true;
global.IS_REACT_ACT_ENVIRONMENT = true;

const MANUAL = {
	id: 'manual',
	label: 'By hand',
	ready: true,
	paid: false,
	runnable: true,
};

/**
 * DeepL as `GET /sources` lists it.
 *
 * @param {Object} more Fields to change.
 * @return {Object} Source.
 */
function deepl( more = {} ) {
	return {
		id: 'deepl',
		label: 'DeepL',
		ready: true,
		reason: null,
		next_step: null,
		paid: true,
		runnable: true,
		capabilities: {
			languages: [ 'en', 'de', 'fr', 'pl' ],
			paid: true,
			unit: 'characters',
			strings: true,
		},
		...more,
	};
}

const NO_KEY = {
	ready: false,
	reason: 'no_key',
	next_step: 'Add your key in Translation sources.',
};

const REFUSED = {
	ready: false,
	reason: 'key_refused',
	next_step: 'Replace the key in Translation sources.',
};

const CONFIG = {
	editions: {
		en: { name: 'English', language: 'en-GB', live: true, rule: 'publish' },
	},
	main: 'de',
	choices: { source: '', status: {} },
	directCopies: 20,
	canManage: true,
	screen: 'translations',
	postId: null,
	filter: { edition: 'en', status: 'missing' },
	resume: null,
	urls: {
		jobs: '/wp-admin/admin.php?page=sitechorus-jobs',
		job: '/wp-admin/admin.php?page=sitechorus-jobs&job=',
		translations: '/wp-admin/admin.php?page=sitechorus-translations',
		settings: '/wp-admin/admin.php?page=sitechorus-settings&tab=sources',
		aiSettings: '',
		editPost: '/wp-admin/post.php?action=edit&post=',
		editTerm: '/wp-admin/term.php',
	},
};

/**
 * A DeepL estimate as `POST /jobs/estimate` answers.
 *
 * @param {Object} more Fields to change.
 * @return {Object} Estimate.
 */
function estimate( more = {} ) {
	return {
		id: 'EST1',
		words: 9800,
		segments: 310,
		cost: null,
		unit: 'characters',
		paid: true,
		kept: 0,
		posts: 12,
		terms: 0,
		strings: 0,
		items: { total: 12, create: 12, update: 0 },
		characters: 61000,
		allowance: {
			used: 20000,
			limit: 500000,
			left: 480000,
			unit: 'characters',
			checked_at: '2026-12-16T09:00:00+00:00',
		},
		sentence:
			'12 pages, 9,800 words, about 61,000 characters. DeepL counts characters against your plan. Your DeepL plan has 480,000 characters left.',
		...more,
	};
}

async function flush() {
	for ( let index = 0; index < 6; index++ ) {
		await act( async () => {
			await Promise.resolve();
		} );
	}
}

let container;
let root;

async function show( request, config = CONFIG ) {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render(
			<TranslateDialog
				request={ request }
				config={ config }
				onClose={ jest.fn() }
			/>
		);
	} );
	await flush();
}

function primary() {
	return container.querySelector( 'button.is-primary' );
}

function card() {
	return container
		.querySelector( 'input[value="deepl"]' )
		.closest( '.sc-choice' );
}

afterEach( () => {
	if ( root ) {
		act( () => root.unmount() );
		root = null;
	}
	if ( container ) {
		container.remove();
	}
	apiFetch.mockClear();
} );

describe( 'the rules', () => {
	test( 'the card says DeepL uses the key, or what to do without a working key', () => {
		expect( deeplHelp( deepl(), true ) ).toBe( 'Uses your DeepL key.' );
		expect( deeplHelp( deepl(), false ) ).toBe( 'Uses your DeepL key.' );
		// Not checked yet counts as usable, as for every source.
		expect( deeplHelp( deepl( { ready: null } ), true ) ).toBe(
			'Uses your DeepL key.'
		);

		expect( deeplHelp( deepl( NO_KEY ), true ) ).toBe(
			'Add your key in Translation sources.'
		);
		expect( deeplHelp( deepl( NO_KEY ), false ) ).toBe(
			'Ask someone who manages SiteChorus to add a DeepL key.'
		);
		expect( deeplHelp( deepl( REFUSED ), true ) ).toBe(
			'DeepL no longer accepts the saved key. Replace the key in Translation sources.'
		);
		expect( deeplHelp( deepl( REFUSED ), false ) ).toBe(
			'DeepL no longer accepts the saved key. Ask someone who manages SiteChorus to replace the DeepL key.'
		);
		expect(
			deeplHelp( deepl( { ...REFUSED, reason: 'key_unreadable' } ), true )
		).toBe(
			'SiteChorus can no longer read the saved DeepL key. Replace the key in Translation sources.'
		);

		// sourceHelp hands DeepL's card to the same rules.
		expect( sourceHelp( deepl( NO_KEY ), 'English', false ) ).toBe(
			'Ask someone who manages SiteChorus to add a DeepL key.'
		);
	} );

	test( '"Set up" leads to Translation sources only for someone who may go there', () => {
		expect( sourceLink( deepl(), CONFIG.urls ) ).toBeNull();
		expect( sourceLink( deepl( NO_KEY ), CONFIG.urls ) ).toEqual( {
			url: CONFIG.urls.settings,
			label: 'Set up',
		} );
		expect( sourceLink( deepl( REFUSED ), CONFIG.urls ) ).toEqual( {
			url: CONFIG.urls.settings,
			label: 'Set up',
		} );
		// The dialog gets no settings address for someone who may not manage.
		expect(
			sourceLink( deepl( NO_KEY ), { ...CONFIG.urls, settings: '' } )
		).toBeNull();
	} );

	test( 'DeepL stands between WordPress AI and UnSpar, and last when it cannot run', () => {
		const ai = { id: 'wordpress-ai', ready: true, runnable: true };
		const unspar = { id: 'unspar', ready: true, runnable: true };
		expect(
			orderSources( [ MANUAL, ai, deepl(), unspar ] ).map(
				( source ) => source.id
			)
		).toEqual( [ 'manual', 'wordpress-ai', 'deepl', 'unspar' ] );
		expect(
			orderSources( [ MANUAL, ai, deepl( NO_KEY ), unspar ] ).map(
				( source ) => source.id
			)
		).toEqual( [ 'manual', 'wordpress-ai', 'unspar', 'deepl' ] );
	} );

	test( 'the footer says when the texts are sent: for UnSpar already for its estimate', () => {
		expect( sentLine( 'deepl' ) ).toBe(
			'Only the texts of these items are sent, with your glossary and translation notes. No text is sent until you click Translate.'
		);
		expect( sentLine( 'wordpress-ai' ) ).toBe( sentLine( 'deepl' ) );
		expect( sentLine( 'unspar' ) ).toBe(
			'Only the texts of these items go to UnSpar, with your glossary and translation notes, already for the estimate. Nothing is charged until you click Translate.'
		);
	} );

	test( 'a run that needs more characters than are left on the plan is a warning', () => {
		expect( overAllowance( null ) ).toBe( false );
		expect( overAllowance( estimate() ) ).toBe( false );
		expect(
			overAllowance(
				estimate( {
					allowance: { ...estimate().allowance, left: 12000 },
				} )
			)
		).toBe( true );
		expect(
			overAllowance(
				estimate( {
					allowance: { ...estimate().allowance, left: 61000 },
				} )
			)
		).toBe( false );
		// A plan without a limit, or an estimate whose check found nothing.
		expect( overAllowance( estimate( { allowance: null } ) ) ).toBe(
			false
		);
		// A source that does not count characters.
		expect(
			overAllowance(
				estimate( {
					characters: null,
					allowance: { ...estimate().allowance, left: 0 },
				} )
			)
		).toBe( false );
	} );
} );

describe( 'the dialog', () => {
	const request = {
		selection: { filter: { edition: 'en', status: 'missing' } },
		editions: [ 'en' ],
	};

	/**
	 * Answers of the API.
	 *
	 * @param {Object} source   DeepL as listed.
	 * @param {Object} answered The estimate.
	 * @return {Object[]} The estimate calls.
	 */
	function answers( source, answered = estimate() ) {
		const estimates = [];
		apiFetch.respond( ( call ) => {
			if ( call.path === '/sitechorus/v1/sources' ) {
				return { items: [ MANUAL, source ] };
			}
			if ( call.path.startsWith( '/sitechorus/v1/jobs/estimate' ) ) {
				estimates.push( call );
				return answered;
			}
			throw new Error( `Unexpected ${ call.path }` );
		} );
		return estimates;
	}

	test( 'a ready DeepL is chosen, with its line, its estimate and the footer about what is sent', async () => {
		const estimates = answers( deepl() );
		await show( request );

		expect(
			container.querySelector( 'input[value="deepl"]' ).checked
		).toBe( true );
		expect( card().textContent ).toContain( 'Uses your DeepL key.' );
		expect( estimates ).toHaveLength( 1 );
		expect( estimates[ 0 ].data.source ).toBe( 'deepl' );
		expect(
			container.querySelector( '[data-sitechorus-estimate]' ).textContent
		).toBe(
			'12 pages, 9,800 words, about 61,000 characters. DeepL counts characters against your plan. Your DeepL plan has 480,000 characters left.'
		);
		expect(
			container.querySelector( '[data-sitechorus-allowance]' )
		).toBeNull();
		expect( container.textContent ).toContain(
			'Only the texts of these items are sent, with your glossary and translation notes. No text is sent until you click Translate.'
		);
		expect( primary().textContent ).toBe( 'Translate 12 posts' );
		expect( primary().disabled ).toBe( false );
	} );

	test( 'a run that needs more than is left on the plan warns in amber and may still start', async () => {
		answers(
			deepl(),
			estimate( {
				allowance: { ...estimate().allowance, left: 12000 },
				sentence:
					'12 pages, 9,800 words, about 61,000 characters. DeepL counts characters against your plan. This run needs about 61,000 characters, but your DeepL plan has 12,000 left. DeepL stops translating when they run out.',
			} )
		);
		await show( request );

		const warning = container.querySelector(
			'[data-sitechorus-allowance]'
		);
		expect( warning ).not.toBeNull();
		expect( warning.classList.contains( 'sc-callout--warn' ) ).toBe( true );
		expect(
			warning.querySelector( '[data-sitechorus-estimate]' ).textContent
		).toContain(
			'This run needs about 61,000 characters, but your DeepL plan has 12,000 left. DeepL stops translating when they run out.'
		);
		expect( primary().disabled ).toBe( false );
	} );

	test( 'without a key, the card is greyed with "Set up" for someone who manages SiteChorus', async () => {
		const estimates = answers( deepl( NO_KEY ) );
		await show( request );

		const radio = container.querySelector( 'input[value="deepl"]' );
		expect( radio.disabled ).toBe( true );
		expect( radio.checked ).toBe( false );
		expect( card().classList.contains( 'sc-choice--off' ) ).toBe( true );
		expect( card().textContent ).toContain(
			'Add your key in Translation sources.'
		);
		const link = card().querySelector( 'a' );
		expect( link.textContent ).toBe( 'Set up' );
		expect( link.getAttribute( 'href' ) ).toBe( CONFIG.urls.settings );
		expect(
			estimates.filter( ( call ) => call.data.source === 'deepl' )
		).toHaveLength( 0 );
	} );

	test( 'someone who may only translate is told whom to ask, with no link', async () => {
		answers( deepl( REFUSED ) );
		await show( request, {
			...CONFIG,
			canManage: false,
			urls: { ...CONFIG.urls, settings: '' },
		} );

		expect( card().classList.contains( 'sc-choice--off' ) ).toBe( true );
		expect( card().textContent ).toContain(
			'DeepL no longer accepts the saved key. Ask someone who manages SiteChorus to replace the DeepL key.'
		);
		expect( card().querySelector( 'a' ) ).toBeNull();
	} );
} );
