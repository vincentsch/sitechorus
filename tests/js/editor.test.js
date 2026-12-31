/**
 * The block editor's Translations panel: a row per language and status
 * with its one action, reading the post again after a save and while a
 * run translates, the unsaved and read-only states, the pre-publish
 * sentences, changing the language, linking and unlinking, market pages,
 * adapted versions, posts kept in one language, equivalents, the Translate
 * dialog's request, the error notices, and the canvas language.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { registerPlugin } from '@wordpress/plugins';
import { resetEditor, setEditor, subscribers } from '@wordpress/data';
import { EditorTranslations } from '../../assets/src/editor/index';
import {
	TranslationsPanel,
	useTranslations,
} from '../../assets/src/editor/panel';
import {
	POLL_MS,
	SEARCH_DELAY_MS,
	SPINNER_DELAY_MS,
	adaptAction,
	chipOf,
	equivalentRows,
	fillUrl,
	linkCandidates,
	marketAction,
	marketReason,
	memberState,
	mergeById,
	otherRows,
	roleAction,
	roleName,
	rowActions,
	prePublishSentences,
	updatingSource,
} from '../../assets/src/editor/logic';
import {
	applyCanvasLanguage,
	watchCanvasLanguage,
} from '../../assets/src/editor/canvas';

global.IS_REACT_ACT_ENVIRONMENT = true;

const edition = ( id, name, more = {} ) => ( {
	id,
	name,
	language: id,
	direction: 'ltr',
	live: true,
	main: false,
	rule: 'publish',
	...more,
} );

const CONFIG = {
	postId: 41,
	postType: 'post',
	postEdition: 'de',
	canTranslate: true,
	editions: [
		edition( 'de', 'German', { language: 'de-DE', main: true } ),
		edition( 'en', 'English', { language: 'en-GB' } ),
		edition( 'fr', 'French', { live: false, rule: 'flag_only' } ),
		edition( 'nl', 'Dutch', { rule: 'draft' } ),
		edition( 'es', 'Spanish' ),
		edition( 'it', 'Italian' ),
		edition( 'pt', 'Portuguese' ),
		edition( 'ar', 'Arabic', { direction: 'rtl' } ),
	],
	sources: {
		manual: 'By hand',
		agent: 'Coding agent',
		'wordpress-ai': 'WordPress AI',
		unspar: 'UnSpar',
	},
	autoUpdates: [ 'wordpress-ai' ],
	urls: {
		compare:
			'/wp-admin/admin.php?page=sitechorus-compare&kind=post&id={id}&edition={edition}',
		changes:
			'/wp-admin/admin.php?page=sitechorus-changes&kind=post&id={id}&edition={edition}',
		edit: '/wp-admin/post.php?action=edit&post={id}',
	},
	readOnly: null,
};

/**
 * A member of `members`.
 *
 * @param {Object} more Fields to change.
 * @return {Object} Member.
 */
function member( more = {} ) {
	return {
		id: null,
		role: 'translation',
		status: 'missing',
		needs_update: false,
		conflicts: 0,
		source: null,
		origin: null,
		changed_parts: null,
		translating: false,
		view: null,
		...more,
	};
}

/**
 * The original post 41 in German, with a translation in every state.
 *
 * @param {Object} members Members to change.
 * @return {Object} The post as `GET /content/post/41` answers.
 */
function original( members = {} ) {
	return {
		id: 41,
		kind: 'post',
		type: 'post',
		title: 'Tomaten richtig gießen',
		edition: 'de',
		group: '01JCGROUP',
		role: 'original',
		source_id: null,
		origin: 'human',
		status: null,
		post_status: 'publish',
		links: {
			admin: '/wp-admin/post.php?post=41&action=edit',
			view: 'https://example.com/tomaten/',
			api: '/sitechorus/v1/content/post/41',
		},
		members: {
			de: member( { id: 41, role: 'original', status: null } ),
			en: member( {
				id: 88,
				status: 'outdated',
				needs_update: true,
				source: 'wordpress-ai',
				changed_parts: 3,
			} ),
			fr: member( {
				id: 90,
				status: 'up_to_date',
				source: 'manual',
				view: 'https://example.com/fr/tomates/',
			} ),
			nl: member( { id: 91, status: 'draft', source: 'wordpress-ai' } ),
			es: member(),
			it: member( { id: 93, status: 'outdated', conflicts: 2 } ),
			pt: member( { translating: true } ),
			ar: member( { id: 95, status: 'unknown_baseline' } ),
			...members,
		},
	};
}

/**
 * An API error as api-fetch rejects with it.
 *
 * @param {string} code    Code.
 * @param {string} message Sentence.
 * @param {number} status  HTTP status.
 * @return {Object} Error.
 */
function apiError( code, message, status = 409 ) {
	return { code, message, data: { status } };
}

/**
 * Answers requests by method and path; a function answer gets the
 * request and may throw the API's error.
 *
 * @param {Object} routes Answers by `METHOD path`.
 */
function serve( routes ) {
	apiFetch.respond( ( request ) => {
		const key = `${ request.method || 'GET' } ${ request.path }`;
		if ( ! ( key in routes ) ) {
			throw new Error( `No answer for ${ key }` );
		}
		const answer = routes[ key ];
		return typeof answer === 'function' ? answer( request ) : answer;
	} );
}

/**
 * The requests sent so far.
 *
 * @return {string[]} `METHOD path` of each.
 */
function sent() {
	return apiFetch.mock.calls.map(
		( [ request ] ) => `${ request.method || 'GET' } ${ request.path }`
	);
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

async function show( config = CONFIG ) {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render( <EditorTranslations config={ config } /> );
	} );
	await flush();
}

async function click( element ) {
	await act( async () => {
		element.click();
	} );
	await flush();
}

async function wait( ms ) {
	await act( async () => {
		jest.advanceTimersByTime( ms );
	} );
	await flush();
}

function panel() {
	return container.querySelector( '[data-panel="sitechorus-translations"]' );
}

function row( id ) {
	return container.querySelector( `li[data-edition="${ id }"]` );
}

function button( label, scope = container ) {
	return Array.from( scope.querySelectorAll( 'button, a' ) ).find(
		( element ) =>
			element.textContent === label ||
			element.firstChild?.textContent === label
	);
}

function notice() {
	const element = container.querySelector( '.components-notice' );
	return element ? element.textContent : null;
}

afterEach( () => {
	if ( root ) {
		act( () => root.unmount() );
		root = null;
	}
	if ( container ) {
		container.remove();
		container = null;
	}
	document.body.innerHTML = '';
	apiFetch.mockClear();
	resetEditor();
	delete window.sitechorus;
	jest.useRealTimers();
} );

test( 'registers the plugin', () => {
	expect( registerPlugin ).toHaveBeenCalledWith(
		'sitechorus',
		expect.objectContaining( { render: expect.any( Function ) } )
	);
} );

describe( 'the rows', () => {
	test( 'one row per other language with its chip and one action', async () => {
		serve( { 'GET /sitechorus/v1/content/post/41': original() } );
		await show();

		expect( panel().querySelector( 'h2' ).textContent ).toBe(
			'Translations'
		);
		expect( panel().className ).toContain( 'sitechorus-editor-panel' );
		const order = Array.from( container.querySelectorAll( 'li' ) ).map(
			( item ) => item.getAttribute( 'data-edition' )
		);
		expect( order ).toEqual( [ 'en', 'fr', 'nl', 'es', 'it', 'pt', 'ar' ] );

		// Outdated: Update…, What changed, Side by side.
		const en = row( 'en' );
		expect( en.querySelector( '.sc-chip--warn' ).textContent ).toBe(
			'Outdated · 3 parts'
		);
		expect( button( 'Update…', en ).tagName ).toBe( 'BUTTON' );
		expect( button( 'Update…', en ).textContent ).toBe(
			'Update… the English version'
		);
		expect( button( 'What changed', en ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/admin.php?page=sitechorus-changes&kind=post&id=41&edition=en'
		);
		expect( button( 'Side by side', en ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/admin.php?page=sitechorus-compare&kind=post&id=41&edition=en'
		);

		// Up to date and hidden: Open, Side by side, View page.
		const fr = row( 'fr' );
		expect(
			fr.querySelector( '.sitechorus-editor-panel__pill' ).textContent
		).toBe( 'Hidden' );
		expect(
			row( 'en' ).querySelector( '.sitechorus-editor-panel__pill' )
		).toBeNull();
		expect( fr.querySelector( '.sc-chip--ok' ).textContent ).toBe(
			'Up to date'
		);
		expect( button( 'Open', fr ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/post.php?action=edit&post=90'
		);
		expect( button( 'View page', fr ).getAttribute( 'href' ) ).toBe(
			'https://example.com/fr/tomates/'
		);
		expect( button( 'Side by side', fr ) ).toBeDefined();

		// Draft: Open draft.
		const nl = row( 'nl' );
		expect( nl.querySelector( '.sc-chip--info' ).textContent ).toBe(
			'Draft'
		);
		expect( button( 'Open draft', nl ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/post.php?action=edit&post=91'
		);
		expect( button( 'Open draft', nl ).textContent ).toBe(
			'Open draft in Dutch'
		);

		// Missing: Translate…
		const es = row( 'es' );
		expect( es.querySelector( '.sc-chip--idle' ).textContent ).toBe(
			'Missing'
		);
		expect( button( 'Translate…', es ).textContent ).toBe(
			'Translate… into Spanish'
		);
		expect( es.querySelector( '.screen-reader-text' ).textContent ).toBe(
			' into Spanish'
		);

		// Needs a decision wins over Outdated: Resolve.
		const it = row( 'it' );
		expect( it.querySelector( '.sc-chip--bad' ).textContent ).toBe(
			'Needs a decision'
		);
		expect( button( 'Resolve', it ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/admin.php?page=sitechorus-compare&kind=post&id=41&edition=it'
		);

		// Translating: a spinner and no action.
		const pt = row( 'pt' );
		const busy = pt.querySelector( '.sc-chip--info.sc-chip--busy' );
		expect( busy.textContent ).toBe( 'Translating' );
		expect( busy.querySelector( '.sc-spin' ) ).not.toBeNull();
		expect( pt.querySelector( 'button, a' ) ).toBeNull();

		// Not checked yet: dashed, Side by side.
		const ar = row( 'ar' );
		expect( ar.querySelector( '.sc-chip--dashed' ).textContent ).toBe(
			'Not checked yet'
		);
		expect( button( 'Side by side', ar ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/admin.php?page=sitechorus-compare&kind=post&id=41&edition=ar'
		);
	} );

	test( 'an outdated translation with an automatic update queued says it updates by itself and offers Update now', () => {
		const queued = rowActions(
			'outdated',
			{ id: 77, status: 'outdated', auto_update_queued: true },
			{ edition: 'de', originalId: 41, urls: {} },
			{ name: 'German' }
		);
		expect( queued.note ).toBe( 'Updates by itself in a few minutes' );
		expect( queued.action ).toMatchObject( {
			translate: true,
			label: 'Update now…',
			hint: 'the German version',
		} );

		const waiting = rowActions(
			'outdated',
			{ id: 77, status: 'outdated', auto_update_queued: false },
			{ edition: 'de', originalId: 41, urls: {} },
			{ name: 'German' }
		);
		expect( waiting.note ).toBeUndefined();
		expect( waiting.action.label ).toBe( 'Update…' );
	} );

	test( 'an outdated translation without a count says Outdated', () => {
		expect( chipOf( 'outdated', null ).label ).toBe( 'Outdated' );
		expect( chipOf( 'outdated', 1 ).label ).toBe( 'Outdated · 1 part' );
		expect( chipOf( 'unknown_baseline' ) ).toMatchObject( {
			tone: 'idle',
			dashed: true,
		} );
	} );

	test( 'a language the post is left untranslated in names its own language and can still be translated', () => {
		expect( chipOf( 'left_untranslated', null, 'English' ) ).toMatchObject(
			{ label: 'Left in English on purpose', tone: 'idle', dashed: true }
		);
		const { action } = rowActions(
			'left_untranslated',
			{ id: null, status: 'left_untranslated' },
			{ edition: 'de', originalId: 41, urls: {} },
			{ name: 'German' }
		);
		expect( action ).toMatchObject( {
			translate: true,
			label: 'Translate…',
			hint: 'into German',
		} );
		const rows = otherRows(
			{
				edition: 'en',
				members: {
					de: {
						id: null,
						role: null,
						status: 'left_untranslated',
						left_untranslated_by: 'type',
					},
				},
			},
			{
				editions: [
					{ id: 'en', name: 'English' },
					{ id: 'de', name: 'German' },
				],
			}
		);
		expect( rows ).toEqual( [
			expect.objectContaining( {
				state: 'left_untranslated',
				original: 'English',
			} ),
		] );
	} );

	test( 'the original says its language and links to its page', async () => {
		serve( { 'GET /sitechorus/v1/content/post/41': original() } );
		await show();
		const line = container.querySelector(
			'.sitechorus-editor-panel__language'
		);
		expect( line.querySelector( 'b' ).textContent ).toBe(
			'German · main language'
		);
		expect( button( 'View page', line ).getAttribute( 'href' ) ).toBe(
			'https://example.com/tomaten/'
		);
	} );

	test( 'a translation names its original and shows its own chip', async () => {
		const translation = {
			...original(),
			id: 88,
			title: 'Watering tomatoes properly',
			edition: 'en',
			role: 'translation',
			source_id: 41,
			links: { view: null },
		};
		serve( {
			'GET /sitechorus/v1/content/post/88': translation,
			'GET /sitechorus/v1/content/post/41': original(),
		} );
		await show( { ...CONFIG, postId: 88, postEdition: 'en' } );

		const line = container.querySelector(
			'.sitechorus-editor-panel__language'
		);
		expect( line.querySelector( 'b' ).textContent ).toBe(
			'English version of "Tomaten richtig gießen"'
		);
		expect( button( 'Original', line ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/post.php?action=edit&post=41'
		);
		expect( button( 'Side by side', line ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/admin.php?page=sitechorus-compare&kind=post&id=41&edition=en'
		);
		expect( line.querySelector( '.sc-chip--warn' ).textContent ).toBe(
			'Outdated · 3 parts'
		);
		expect( button( 'What changed', line ) ).toBeDefined();

		// The original's row: muted "Original", no action.
		const de = row( 'de' );
		expect(
			de.querySelector( '.sitechorus-editor-panel__muted' ).textContent
		).toBe( 'Original' );
		expect( de.querySelector( 'button, a' ) ).toBeNull();
		expect( row( 'en' ) ).toBeNull();

		// No pre-publish check for a translation.
		expect( container.querySelector( '[data-prepublish]' ) ).toBeNull();
	} );

	test( 'a translation whose original cannot be read says only its language', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/88': {
				...original(),
				id: 88,
				edition: 'en',
				role: 'translation',
				source_id: 41,
			},
			'GET /sitechorus/v1/content/post/41': () => {
				throw apiError( 'rest_forbidden', 'Sorry.', 403 );
			},
		} );
		await show( { ...CONFIG, postId: 88, postEdition: 'en' } );
		expect(
			container.querySelector( '.sitechorus-editor-panel__language b' )
				.textContent
		).toBe( 'English version' );
		expect( notice() ).toBeNull();
	} );

	test( 'a version leads to its edit screen only when the person may edit it', () => {
		const context = { edition: 'fr', originalId: 41, urls: CONFIG.urls };
		const french = { name: 'French' };
		const published = {
			id: 90,
			status: 'up_to_date',
			view: 'https://example.com/fr/tomates/',
		};
		const labels = ( links ) => links.map( ( link ) => link.label );

		// May edit it, or an older answer that does not say: the edit screen.
		[ true, undefined ].forEach( ( editable ) => {
			const { action, links } = rowActions(
				'up_to_date',
				{ ...published, editable },
				context,
				french
			);
			expect( action.url ).toBe(
				'/wp-admin/post.php?action=edit&post=90'
			);
			expect( labels( links ) ).toEqual( [
				'Side by side',
				'View page',
			] );
		} );
		expect(
			rowActions(
				'draft',
				{ id: 91, status: 'draft', view: null, editable: true },
				context,
				french
			).action.url
		).toBe( '/wp-admin/post.php?action=edit&post=91' );

		// May not: the page visitors see, which Open already leads to.
		const shown = rowActions(
			'up_to_date',
			{ ...published, editable: false },
			context,
			french
		);
		expect( shown.action ).toEqual( {
			url: 'https://example.com/fr/tomates/',
			label: 'Open',
			hint: 'the French version',
		} );
		expect( labels( shown.links ) ).toEqual( [ 'Side by side' ] );

		// A draft has no public address: plain text, still with its hint.
		expect(
			rowActions(
				'draft',
				{ id: 91, status: 'draft', view: null, editable: false },
				context,
				french
			).action
		).toEqual( { url: null, label: 'Open draft', hint: 'in French' } );

		// An outdated adapted version opens at its page too.
		const adapted = rowActions(
			'outdated',
			{
				id: 98,
				role: 'adaptation',
				status: 'outdated',
				view: 'https://example.com/fr/tomates-adaptees/',
				editable: false,
			},
			context,
			french
		);
		expect( adapted.links[ 0 ] ).toEqual( {
			url: 'https://example.com/fr/tomates-adaptees/',
			label: 'Open',
			hint: 'the French version',
		} );
	} );

	test( 'the rows link a version the person may not edit to its page, or name it as plain text', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': original( {
				fr: member( {
					id: 90,
					status: 'up_to_date',
					source: 'manual',
					view: 'https://example.com/fr/tomates/',
					editable: false,
				} ),
				nl: member( {
					id: 91,
					status: 'draft',
					source: 'wordpress-ai',
					editable: false,
				} ),
			} ),
		} );
		await show();

		const fr = row( 'fr' );
		expect( button( 'Open', fr ).getAttribute( 'href' ) ).toBe(
			'https://example.com/fr/tomates/'
		);
		expect( button( 'Open', fr ).textContent ).toBe(
			'Open the French version'
		);
		expect( button( 'View page', fr ) ).toBeUndefined();
		expect( button( 'Side by side', fr ) ).toBeDefined();

		const nl = row( 'nl' );
		expect( nl.querySelector( 'a, button' ) ).toBeNull();
		expect(
			nl.querySelector( '.sitechorus-editor-panel__action' ).textContent
		).toBe( 'Open draft in Dutch' );
		expect(
			nl.querySelector(
				'.sitechorus-editor-panel__action .screen-reader-text'
			).textContent
		).toBe( ' in Dutch' );
	} );

	test( 'a translation links an original the person may not edit to its page, or names it as plain text', async () => {
		const translation = ( own ) => ( {
			...original( {
				de: member( {
					id: 41,
					role: 'original',
					status: null,
					editable: false,
					...own,
				} ),
			} ),
			id: 88,
			title: 'Watering tomatoes properly',
			edition: 'en',
			role: 'translation',
			source_id: 41,
			links: { view: null },
		} );
		serve( {
			'GET /sitechorus/v1/content/post/88': translation( {
				view: 'https://example.com/tomaten/',
			} ),
			'GET /sitechorus/v1/content/post/41': original(),
		} );
		await show( { ...CONFIG, postId: 88, postEdition: 'en' } );

		const line = container.querySelector(
			'.sitechorus-editor-panel__language'
		);
		expect( button( 'Original', line ).getAttribute( 'href' ) ).toBe(
			'https://example.com/tomaten/'
		);
		expect( button( 'Side by side', line ) ).toBeDefined();
	} );

	test( 'an original the person may neither edit nor see published is plain text', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/88': {
				...original( {
					de: member( {
						id: 41,
						role: 'original',
						status: null,
						editable: false,
					} ),
				} ),
				id: 88,
				edition: 'en',
				role: 'translation',
				source_id: 41,
				links: { view: null },
			},
			'GET /sitechorus/v1/content/post/41': original(),
		} );
		await show( { ...CONFIG, postId: 88, postEdition: 'en' } );

		const links = container.querySelector(
			'.sitechorus-editor-panel__language .sitechorus-editor-panel__links'
		);
		expect( button( 'Original', links ) ).toBeUndefined();
		expect( links.textContent ).toContain( 'Original' );
		expect( button( 'Side by side', links ) ).toBeDefined();
	} );
} );

describe( 'the Translate dialog', () => {
	test( 'opens for the original and the row’s language', async () => {
		const open = jest.fn();
		window.sitechorus = { translate: { open } };
		serve( { 'GET /sitechorus/v1/content/post/41': original() } );
		await show();

		const translate = button( 'Translate…', row( 'es' ) );
		await click( translate );
		expect( open ).toHaveBeenCalledWith(
			{
				selection: { objects: [ { kind: 'post', id: 41 } ] },
				editions: [ 'es' ],
				title: 'Tomaten richtig gießen',
				from: 'editor',
			},
			translate
		);

		await click( button( 'Update…', row( 'en' ) ) );
		expect( open.mock.calls[ 1 ][ 0 ].editions ).toEqual( [ 'en' ] );
		// One missing language: no "Translate all missing…".
		expect( button( 'Translate all missing…' ) ).toBeUndefined();
	} );

	test( 'from a translation it translates the original; all missing at once', async () => {
		const open = jest.fn();
		window.sitechorus = { translate: { open } };
		serve( {
			'GET /sitechorus/v1/content/post/88': {
				...original( { pt: member() } ),
				id: 88,
				edition: 'en',
				role: 'translation',
				source_id: 41,
			},
			'GET /sitechorus/v1/content/post/41': original(),
		} );
		await show( { ...CONFIG, postId: 88, postEdition: 'en' } );

		await click( button( 'Translate all missing…' ) );
		expect( open ).toHaveBeenCalledWith(
			{
				selection: { objects: [ { kind: 'post', id: 41 } ] },
				editions: [ 'es', 'pt' ],
				title: 'Tomaten richtig gießen',
				from: 'editor',
			},
			button( 'Translate all missing…' )
		);
	} );

	test( 'its sitechorus-translated event reads the post again', async () => {
		serve( { 'GET /sitechorus/v1/content/post/41': original() } );
		await show();
		expect( sent() ).toHaveLength( 1 );
		await act( async () => {
			document.dispatchEvent(
				new window.CustomEvent( 'sitechorus-translated' )
			);
		} );
		await flush();
		expect( sent() ).toEqual( [
			'GET /sitechorus/v1/content/post/41',
			'GET /sitechorus/v1/content/post/41',
		] );
	} );
} );

describe( 'reading the post again', () => {
	test( 'after a save completes, not after an autosave or a failed save', async () => {
		let answer = original( { pt: member() } );
		serve( { 'GET /sitechorus/v1/content/post/41': () => answer } );
		await show();
		expect( sent() ).toHaveLength( 1 );

		answer = original( {
			pt: member(),
			fr: member( { id: 90, status: 'outdated', changed_parts: 2 } ),
		} );
		await act( async () => setEditor( { saving: true } ) );
		await act( async () => setEditor( { saving: false } ) );
		await flush();
		expect( sent() ).toHaveLength( 2 );
		expect( row( 'fr' ).querySelector( '.sc-chip' ).textContent ).toBe(
			'Outdated · 2 parts'
		);

		await act( async () =>
			setEditor( { saving: true, autosaving: true } )
		);
		await act( async () =>
			setEditor( { saving: false, autosaving: false } )
		);
		await flush();
		expect( sent() ).toHaveLength( 2 );

		await act( async () => setEditor( { saving: true } ) );
		await act( async () =>
			setEditor( { saving: false, succeeded: false } )
		);
		await flush();
		expect( sent() ).toHaveLength( 2 );
	} );

	test( 'every 5 seconds while a language is translating, then stops', async () => {
		jest.useFakeTimers();
		let polls = 0;
		serve( {
			'GET /sitechorus/v1/content/post/41': () => {
				polls++;
				return polls < 3
					? original()
					: original( {
							pt: member( {
								id: 96,
								status: 'up_to_date',
							} ),
						} );
			},
		} );
		await show();
		expect( POLL_MS ).toBe( 5000 );
		expect( polls ).toBe( 1 );

		await wait( POLL_MS - 1 );
		expect( polls ).toBe( 1 );
		await wait( 1 );
		expect( polls ).toBe( 2 );
		await wait( POLL_MS );
		expect( polls ).toBe( 3 );
		expect( row( 'pt' ).querySelector( '.sc-chip' ).textContent ).toBe(
			'Up to date'
		);

		await wait( POLL_MS * 3 );
		expect( polls ).toBe( 3 );
	} );

	test( 'a failed read while polling keeps the rows and tries again', async () => {
		jest.useFakeTimers();
		let polls = 0;
		serve( {
			'GET /sitechorus/v1/content/post/41': () => {
				polls++;
				if ( polls === 2 ) {
					throw { code: 'fetch_error', message: 'Network down.' };
				}
				if ( polls === 4 ) {
					throw {
						code: 'rest_cookie_invalid_nonce',
						message: 'Cookie check failed.',
						data: { status: 403 },
					};
				}
				return original();
			},
		} );
		await show();

		await wait( POLL_MS );
		expect( polls ).toBe( 2 );
		expect( container.querySelector( '.components-notice' ) ).toBeNull();
		expect( row( 'pt' ) ).not.toBeNull();

		await wait( POLL_MS );
		expect( polls ).toBe( 3 );
		await wait( POLL_MS );
		expect( polls ).toBe( 4 );
		expect( container.textContent ).toContain(
			'Your login expired. Reload the page and log in again.'
		);
		expect( row( 'pt' ) ).not.toBeNull();
	} );

	test( 'a spinner only when the first load is slow', async () => {
		jest.useFakeTimers();
		let release;
		serve( {
			'GET /sitechorus/v1/content/post/41': () =>
				new Promise( ( resolve ) => {
					release = () => resolve( original() );
				} ),
		} );
		await show();
		const loading = container.querySelector(
			'.sitechorus-editor-panel__loading'
		);
		expect( loading ).not.toBeNull();
		expect( loading.querySelector( '.components-spinner' ) ).toBeNull();

		await wait( SPINNER_DELAY_MS );
		expect(
			container.querySelector(
				'.sitechorus-editor-panel__loading .components-spinner'
			)
		).not.toBeNull();

		await act( async () => release() );
		await flush();
		expect(
			container.querySelector( '.sitechorus-editor-panel__loading' )
		).toBeNull();
		expect( row( 'en' ) ).not.toBeNull();
	} );

	test( 'timers and subscriptions end when the panel goes', async () => {
		jest.useFakeTimers();
		// A language is translating, so the panel polls.
		serve( { 'GET /sitechorus/v1/content/post/41': original() } );
		await show();
		expect( subscribers() ).toBeGreaterThan( 0 );

		act( () => root.unmount() );
		root = null;
		expect( subscribers() ).toBe( 0 );

		await wait( POLL_MS * 3 );
		setEditor( { saving: true } );
		setEditor( { saving: false } );
		document.dispatchEvent(
			new window.CustomEvent( 'sitechorus-translated' )
		);
		await flush();
		expect( sent() ).toHaveLength( 1 );
	} );
} );

describe( 'other states', () => {
	test( 'an unsaved post only asks to save it', async () => {
		setEditor( { isNew: true, status: 'auto-draft' } );
		serve( {} );
		await show();
		expect( panel().textContent ).toBe(
			'TranslationsSave the post to add translations.'
		);
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'without the right to translate: the rows, no actions, no requests', async () => {
		serve( {} );
		await show( {
			...CONFIG,
			canTranslate: false,
			readOnly: {
				rows: [
					{ edition: 'en', status: 'outdated' },
					{ edition: 'fr', status: 'missing' },
					{ edition: 'nl', status: 'decision' },
					{ edition: 'ar', status: 'unknown_baseline' },
				],
			},
		} );
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( panel().querySelector( 'button, a' ) ).toBeNull();
		expect(
			Array.from( panel().querySelectorAll( '.sc-chip' ) ).map(
				( chip ) => chip.textContent
			)
		).toEqual( [
			'Outdated',
			'Missing',
			'Needs a decision',
			'Not checked yet',
		] );
		expect( row( 'fr' ).textContent ).toContain( 'Hidden' );
		expect( panel().textContent ).toContain(
			'Ask an administrator to let you translate.'
		);
		expect( container.querySelector( '[data-prepublish]' ) ).toBeNull();
	} );
} );

describe( 'the pre-publish check', () => {
	test( 'names the versions marked outdated and what each language does', () => {
		const detail = original( {
			en: member( {
				id: 88,
				status: 'up_to_date',
				source: 'wordpress-ai',
				origin: 'machine:wordpress-ai',
			} ),
			fr: member( {
				id: 90,
				status: 'up_to_date',
				source: 'wordpress-ai',
				origin: 'machine:wordpress-ai',
			} ),
			nl: member( {
				id: 91,
				status: 'outdated',
				source: 'wordpress-ai',
				origin: 'machine:wordpress-ai',
			} ),
			it: member( {
				id: 93,
				status: 'draft',
				source: 'agent',
				origin: 'agent',
			} ),
			pt: member(),
			ar: member( { id: 95, status: 'unknown_baseline' } ),
		} );
		expect( prePublishSentences( detail, CONFIG ) ).toEqual( [
			'The English, French, Dutch and Italian versions are marked outdated when you publish this.',
			'English updates itself with WordPress AI and publishes; Dutch updates itself with WordPress AI as a draft.',
			'Update French and Italian afterwards with "Update…" in the Translations panel.',
		] );

		const one = original( {
			en: member( {
				id: 88,
				status: 'up_to_date',
				source: 'manual',
				origin: 'human',
			} ),
			fr: member(),
			nl: member(),
			it: member(),
			pt: member(),
			ar: member(),
		} );
		expect( prePublishSentences( one, CONFIG ) ).toEqual( [
			'The English version is marked outdated when you publish this.',
			'Update English afterwards with "Update…" in the Translations panel.',
		] );
	} );

	test( 'follows the origin, so a page a person corrected keeps updating itself', () => {
		const corrected = original( {
			en: member( {
				id: 88,
				status: 'up_to_date',
				source: 'manual',
				origin: 'machine:unspar',
			} ),
			fr: member(),
			nl: member(),
			it: member(),
			pt: member(),
			ar: member(),
		} );
		const on = { ...CONFIG, autoUpdates: [ 'unspar' ] };
		expect( prePublishSentences( corrected, on ) ).toEqual( [
			'The English version is marked outdated when you publish this.',
			'English updates itself with UnSpar and publishes.',
		] );
		expect(
			updatingSource(
				on.editions[ 1 ],
				corrected.members.en,
				on.autoUpdates
			)
		).toBe( 'unspar' );
	} );

	test( 'asks for an update by hand when the source has automatic updates off', () => {
		const made = original( {
			en: member( {
				id: 88,
				status: 'up_to_date',
				source: 'wordpress-ai',
				origin: 'machine:wordpress-ai',
			} ),
			fr: member(),
			nl: member(),
			it: member(),
			pt: member(),
			ar: member(),
		} );
		expect(
			prePublishSentences( made, { ...CONFIG, autoUpdates: [] } )
		).toEqual( [
			'The English version is marked outdated when you publish this.',
			'Update English afterwards with "Update…" in the Translations panel.',
		] );
		expect(
			prePublishSentences( made, {
				...CONFIG,
				autoUpdates: undefined,
			} )[ 1 ]
		).toBe(
			'Update English afterwards with "Update…" in the Translations panel.'
		);
	} );

	test( 'a language that only marks outdated never updates itself', () => {
		const french = CONFIG.editions.find( ( one ) => one.id === 'fr' );
		expect(
			updatingSource(
				french,
				member( { origin: 'machine:wordpress-ai' } ),
				[ 'wordpress-ai' ]
			)
		).toBeNull();
		expect(
			updatingSource(
				CONFIG.editions[ 1 ],
				member( { origin: 'machine:' } ),
				[ '' ]
			)
		).toBeNull();
	} );

	test( 'says nothing for a translation, an unlinked post or no tracked translations', () => {
		expect( prePublishSentences( null, CONFIG ) ).toEqual( [] );
		expect(
			prePublishSentences(
				{ ...original(), role: 'translation' },
				CONFIG
			)
		).toEqual( [] );
		const untracked = original();
		Object.keys( untracked.members ).forEach( ( id ) => {
			if ( id !== 'de' ) {
				untracked.members[ id ] = member();
			}
		} );
		expect( prePublishSentences( untracked, CONFIG ) ).toEqual( [] );
	} );

	test( 'shows in the pre-publish panel for an original', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': original( {
				en: member( {
					id: 88,
					status: 'up_to_date',
					source: 'wordpress-ai',
					origin: 'machine:wordpress-ai',
				} ),
				fr: member(),
				nl: member(),
				it: member(),
				ar: member(),
			} ),
		} );
		await show();
		const check = container.querySelector( '[data-prepublish]' );
		expect( check.textContent ).toBe(
			'TranslationsThe English version is marked outdated when you publish this. English updates itself with WordPress AI and publishes.'
		);
		expect( check.querySelector( 'button, a' ) ).toBeNull();
	} );
} );

describe( 'an unlinked post', () => {
	const unlinked = ( more = {} ) => ( {
		...original( {
			de: member( { id: 41, role: null, status: null } ),
			en: member(),
			fr: member(),
			nl: member(),
			it: member(),
			pt: member(),
			ar: member(),
			es: member(),
		} ),
		group: null,
		role: null,
		...more,
	} );

	test( 'Change saves its language with PATCH and reads it again', async () => {
		let detail = unlinked();
		const patches = [];
		serve( {
			'GET /sitechorus/v1/content/post/41': () => detail,
			'PATCH /sitechorus/v1/content/post/41': ( request ) => {
				patches.push( request.data );
				detail = unlinked( { edition: 'en' } );
				return { action: 'assign_edition', changed: true };
			},
		} );
		await show();
		const line = container.querySelector(
			'.sitechorus-editor-panel__language'
		);
		expect( line.querySelector( 'b' ).textContent ).toBe( 'German' );

		await click( button( 'Change', line ) );
		const select = line.querySelector( 'select' );
		expect( document.activeElement ).toBe( select );
		expect( line.textContent ).toContain(
			'Linked pages cannot change language. Unlink first.'
		);
		await act( async () => {
			select.value = 'en';
			select.dispatchEvent(
				new window.Event( 'change', { bubbles: true } )
			);
		} );
		await click( button( 'Save', line ) );

		expect( patches ).toEqual( [ { edition: 'en' } ] );
		expect( sent() ).toEqual( [
			'GET /sitechorus/v1/content/post/41',
			'PATCH /sitechorus/v1/content/post/41',
			'GET /sitechorus/v1/content/post/41',
		] );
		expect(
			container.querySelector( '.sitechorus-editor-panel__language b' )
				.textContent
		).toBe( 'English' );
		expect( container.querySelector( 'select' ) ).toBeNull();
		expect( row( 'de' ) ).not.toBeNull();
	} );

	test( 'a refused change shows the API’s sentence', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': unlinked(),
			'PATCH /sitechorus/v1/content/post/41': () => {
				throw apiError(
					'sitechorus_object_linked',
					'This page is linked to translations. Unlink it first.'
				);
			},
		} );
		await show();
		await click( button( 'Change' ) );
		const select = container.querySelector( 'select' );
		await act( async () => {
			select.value = 'fr';
			select.dispatchEvent(
				new window.Event( 'change', { bubbles: true } )
			);
		} );
		await click( button( 'Save' ) );
		expect( notice() ).toBe(
			'This page is linked to translations. Unlink it first.'
		);
		expect( container.querySelector( 'select' ) ).not.toBeNull();
	} );

	test( 'links to a page in another language found by search', async () => {
		jest.useFakeTimers();
		let detail = unlinked();
		const searches = [];
		const links = [];
		const items = [
			// Same language: left out.
			{ id: 50, title: 'Bohnen säen', edition: 'de', group: null },
			// Unlinked, other language: offered.
			{ id: 60, title: 'Watering tomatoes', edition: 'en', group: null },
			// Linked, its translations have a German page: left out.
			{
				id: 61,
				title: 'Sowing beans',
				edition: 'en',
				group: '01JCOTHER',
				translations: { de: { id: 50, status: 'up_to_date' } },
			},
			// Linked, no German page yet: offered.
			{
				id: 62,
				title: 'Arroser les tomates',
				edition: 'fr',
				group: '01JCTHIRD',
				translations: { de: { id: null, status: 'missing' } },
			},
		];
		apiFetch.respond( ( request ) => {
			if ( request.path.startsWith( '/sitechorus/v1/content?' ) ) {
				searches.push( request.path );
				return {
					items: request.path.includes( 'search=nothing' )
						? []
						: items,
					next_cursor: null,
				};
			}
			if ( request.path === '/sitechorus/v1/groups' ) {
				links.push( request );
				detail = original();
				return { group: '01JCGROUP' };
			}
			return detail;
		} );
		await show();

		const opener = button( 'Link to an existing page…' );
		await click( opener );
		const dialog = container.querySelector( '[role="dialog"]' );
		expect( dialog.getAttribute( 'aria-label' ) ).toBe(
			'Link to an existing page'
		);
		expect( searches ).toEqual( [] );
		await wait( SEARCH_DELAY_MS );
		// What is missing in German and what is left untranslated there: both can be linked.
		expect( searches ).toEqual( [
			'/sitechorus/v1/content?kind=post&post_type=post&edition=de&status=missing&limit=20',
			'/sitechorus/v1/content?kind=post&post_type=post&edition=de&status=left_untranslated&limit=20',
		] );
		expect(
			Array.from( dialog.querySelectorAll( 'li button' ) ).map(
				( item ) => item.textContent
			)
		).toEqual( [
			'Watering tomatoes · English',
			'Arroser les tomates · French',
		] );

		const search = dialog.querySelector( 'input[type="search"]' );
		await act( async () => {
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set;
			setter.call( search, 'nothing' );
			search.dispatchEvent(
				new window.Event( 'input', { bubbles: true } )
			);
		} );
		await wait( SEARCH_DELAY_MS - 1 );
		expect( searches ).toHaveLength( 2 );
		await wait( 1 );
		expect( searches[ 2 ] ).toBe(
			'/sitechorus/v1/content?kind=post&post_type=post&edition=de&status=missing&search=nothing&limit=20'
		);
		expect( dialog.textContent ).toContain(
			'No pages in other languages match.'
		);

		await act( async () => {
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set;
			setter.call( search, 'tomat' );
			search.dispatchEvent(
				new window.Event( 'input', { bubbles: true } )
			);
		} );
		await wait( SEARCH_DELAY_MS );
		await click( button( 'Watering tomatoes · English', dialog ) );
		expect( links.map( ( request ) => request.method ) ).toEqual( [
			'POST',
		] );
		expect( links[ 0 ].data ).toEqual( {
			members: [
				{ kind: 'post', id: 41 },
				{ kind: 'post', id: 60 },
			],
		} );
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect(
			container.querySelector( '.sitechorus-editor-panel__language b' )
				.textContent
		).toBe( 'German · main language' );
	} );

	test( 'Escape closes the link dialog and the focus returns', async () => {
		serve( { 'GET /sitechorus/v1/content/post/41': unlinked() } );
		await show();
		const opener = button( 'Link to an existing page…' );
		opener.focus();
		await click( opener );
		const dialog = container.querySelector( '[role="dialog"]' );
		await act( async () => {
			dialog.dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: 'Escape',
					bubbles: true,
				} )
			);
		} );
		await flush();
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( document.activeElement ).toBe( opener );
	} );

	test( 'the search offers pages in other languages without a version in this one', () => {
		expect(
			linkCandidates(
				[
					{ id: 41, edition: 'en', group: null },
					{ id: 2, edition: 'en', group: null },
					{ id: 3, edition: 'de', group: null },
					{
						id: 4,
						edition: 'fr',
						group: 'G',
						translations: { de: { id: 9, status: 'draft' } },
					},
					{ id: 5, edition: 'fr', group: 'G', translations: {} },
					{
						id: 6,
						edition: 'fr',
						group: 'H',
						translations: {
							de: { id: null, status: 'left_untranslated' },
						},
					},
				],
				'de',
				41
			).map( ( item ) => item.id )
		).toEqual( [ 2, 6 ] );
		expect(
			mergeById( [
				[ { id: 1 }, { id: 2 } ],
				[ { id: 2 }, { id: 3 } ],
			] )
		).toEqual( [ { id: 1 }, { id: 2 }, { id: 3 } ] );
	} );
} );

describe( 'market pages', () => {
	// German at the root, and German (Austria) that shows German pages at /at/.
	const MARKET = {
		...CONFIG,
		postType: 'page',
		editions: [
			edition( 'de', 'German', { language: 'de-DE', main: true } ),
			edition( 'en', 'English', { language: 'en-GB' } ),
			edition( 'de-at', 'German (Austria)', { language: 'de-AT' } ),
		],
		markets: [ 'de-at' ],
		typeName: 'Pages',
		urls: {
			...CONFIG.urls,
			marketPages: '/wp-admin/admin.php?page=settings#market-pages',
		},
	};
	const shown = member( {
		status: 'market_page',
		url: 'https://example.com/at/tomaten/',
	} );
	const notShown = ( reason, taken = null ) =>
		member( {
			status: 'left_untranslated',
			left_untranslated_by: 'market',
			market_reason: reason,
			taken_by: taken,
		} );
	const leftOut = notShown( 'left_out' );
	const holder = {
		kind: 'post',
		id: 57,
		edition: 'de-at',
		title: 'Tomaten Wien',
	};
	const page = ( austria, more = {} ) => ( {
		...original( {
			en: member( { id: 88, status: 'up_to_date', source: 'manual' } ),
			'de-at': austria,
		} ),
		type: 'page',
		...more,
	} );
	const austria = { id: 'de-at', name: 'German (Austria)' };
	const context = { edition: 'de-at', originalId: 41, urls: {} };

	test( 'a market page and a page left out of a market have chips of their own', () => {
		expect( memberState( shown ) ).toBe( 'market_page' );
		expect( memberState( leftOut ) ).toBe( 'not_in_market' );
		expect(
			memberState(
				member( {
					status: 'left_untranslated',
					left_untranslated_by: 'item',
				} )
			)
		).toBe( 'left_untranslated' );
		expect( chipOf( 'market_page' ) ).toEqual( {
			label: 'Market page',
			tone: 'info',
			dashed: false,
			busy: false,
		} );
		expect( chipOf( 'not_in_market' ) ).toMatchObject( {
			label: 'Not in this market',
			tone: 'idle',
			dashed: true,
		} );
	} );

	test( 'a market page is viewed at its market address and can be left out', () => {
		expect( rowActions( 'market_page', shown, context, austria ) ).toEqual(
			{
				action: {
					url: 'https://example.com/at/tomaten/',
					label: 'View',
					hint: 'in German (Austria)',
				},
				links: [ marketAction( austria, false ) ],
			}
		);
		expect( marketAction( austria, false ) ).toEqual( {
			market: { edition: 'de-at', shown: false },
			label: 'Leave out of German (Austria)',
			hint: '',
		} );
		// Without an address there is nothing to view.
		expect(
			rowActions( 'market_page', { ...shown, url: null }, context, {
				name: 'German (Austria)',
			} )
		).toEqual( {
			action: null,
			links: [ marketAction( austria, false ) ],
		} );
	} );

	test( 'each reason a page is not in the market has its sentence', () => {
		const sentence = ( entry ) => marketReason( entry, 'Posts', austria );
		expect( sentence( leftOut ) ).toBe( 'Left out of German (Austria).' );
		expect( sentence( notShown( 'type' ) ) ).toBe(
			'Posts are not chosen for market pages.'
		);
		expect( sentence( notShown( 'address', holder ) ) ).toBe(
			'"Tomaten Wien" has this address in German (Austria).'
		);
		expect(
			sentence( notShown( 'address', { ...holder, title: '' } ) )
		).toBe( 'post 57 has this address in German (Austria).' );
		expect( sentence( notShown( 'address' ) ) ).toBe(
			'Another page has this address in German (Austria).'
		);
		expect( sentence( shown ) ).toBe( '' );
		expect( sentence( member() ) ).toBe( '' );
	} );

	test( 'the action fits the reason', () => {
		const urls = MARKET.urls;
		const actions = ( entry, more = {} ) =>
			rowActions(
				'not_in_market',
				entry,
				{ ...context, urls: { ...urls, ...more } },
				austria
			);
		const translates = {
			translate: true,
			label: 'Translate…',
			hint: 'into German (Austria)',
		};
		expect( actions( leftOut ) ).toEqual( {
			action: {
				market: { edition: 'de-at', shown: true },
				label: 'Show in German (Austria)',
				hint: '',
			},
			links: [],
		} );
		// A kind that is not chosen: a version of its own, or the settings for people who may change them.
		expect( actions( notShown( 'type' ) ) ).toEqual( {
			action: translates,
			links: [
				{
					url: urls.marketPages,
					label: 'Choose market pages',
					hint: '',
				},
			],
		} );
		expect( actions( notShown( 'type' ), { marketPages: '' } ) ).toEqual( {
			action: translates,
			links: [],
		} );
		// The page in the way, for people who may see it.
		expect( actions( notShown( 'address', holder ) ) ).toEqual( {
			action: {
				url: '/wp-admin/post.php?action=edit&post=57',
				label: 'Open',
				hint: '"Tomaten Wien"',
			},
			links: [],
		} );
		expect(
			actions(
				notShown( 'address', {
					...holder,
					editable: true,
					view: 'https://example.com/at/tomaten/',
				} )
			).action.url
		).toBe( '/wp-admin/post.php?action=edit&post=57' );
		// Its editor would refuse people who may read it but not edit it: they are led to its page.
		expect(
			actions(
				notShown( 'address', {
					...holder,
					editable: false,
					view: 'https://example.com/at/tomaten/',
				} )
			)
		).toEqual( {
			action: {
				url: 'https://example.com/at/tomaten/',
				label: 'Open',
				hint: '"Tomaten Wien"',
			},
			links: [],
		} );
		// Without a page to lead to, translating is the step, as when they may not read it.
		expect(
			actions(
				notShown( 'address', {
					...holder,
					editable: false,
					view: null,
				} )
			)
		).toEqual( { action: translates, links: [] } );
		expect( actions( notShown( 'address' ) ) ).toEqual( {
			action: translates,
			links: [],
		} );
	} );

	test( 'a page shown as a market page can be linked as that language’s version', () => {
		expect(
			linkCandidates(
				[
					{
						id: 7,
						edition: 'de',
						group: 'G',
						translations: {
							'de-at': { id: null, status: 'market_page' },
						},
					},
					{
						id: 8,
						edition: 'de',
						group: 'H',
						translations: {
							'de-at': { id: 12, status: 'up_to_date' },
						},
					},
				],
				'de-at',
				41
			).map( ( item ) => item.id )
		).toEqual( [ 7 ] );
	} );

	test( 'the row reads Market page with View, and Leave out of turns it with POST market-page', async () => {
		let detail = page( shown );
		const posts = [];
		serve( {
			'GET /sitechorus/v1/content/post/41': () => detail,
			'POST /sitechorus/v1/content/post/41/market-page': ( request ) => {
				posts.push( request.data );
				detail = page( request.data.shown ? shown : leftOut );
				return { action: 'market_page', changed: true };
			},
		} );
		await show( MARKET );

		const at = row( 'de-at' );
		expect(
			at.querySelector( '.sitechorus-editor-panel__name' ).textContent
		).toBe( 'German (Austria)' );
		expect( at.querySelector( '.sc-chip--info' ).textContent ).toBe(
			'Market page'
		);
		expect( button( 'View', at ).getAttribute( 'href' ) ).toBe(
			'https://example.com/at/tomaten/'
		);
		expect( button( 'View', at ).textContent ).toBe(
			'View in German (Austria)'
		);
		expect( button( 'Translate…', at ) ).toBeUndefined();

		await click( button( 'Leave out of German (Austria)', at ) );
		expect( posts ).toEqual( [ { edition: 'de-at', shown: false } ] );
		expect( sent() ).toEqual( [
			'GET /sitechorus/v1/content/post/41',
			'POST /sitechorus/v1/content/post/41/market-page',
			'GET /sitechorus/v1/content/post/41',
		] );

		// The row turns, and the focus moves to its new action.
		const turned = row( 'de-at' );
		const chip = turned.querySelector( '.sc-chip--idle.sc-chip--dashed' );
		expect( chip.textContent ).toBe( 'Not in this market' );
		expect(
			turned.querySelector( '.sitechorus-editor-panel__reason' )
				.textContent
		).toBe( 'Left out of German (Austria).' );
		const again = button( 'Show in German (Austria)', turned );
		expect( again.getAttribute( 'data-sitechorus-market' ) ).toBe( 'show' );
		expect( document.activeElement ).toBe( again );

		await click( again );
		expect( posts[ 1 ] ).toEqual( { edition: 'de-at', shown: true } );
		expect(
			row( 'de-at' ).querySelector( '.sc-chip--info' ).textContent
		).toBe( 'Market page' );
		expect(
			row( 'de-at' ).querySelector( '.sitechorus-editor-panel__reason' )
		).toBeNull();
		expect( document.activeElement ).toBe(
			button( 'View', row( 'de-at' ) )
		);
	} );

	test( 'a kind not shown as market pages is translated, and a refusal shows the API’s sentence', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': page( notShown( 'type' ) ),
		} );
		await show( MARKET );
		expect( button( 'Translate…', row( 'de-at' ) ).textContent ).toBe(
			'Translate… into German (Austria)'
		);
		expect( button( 'Show in German (Austria)' ) ).toBeUndefined();
		expect(
			row( 'de-at' ).querySelector( '.sitechorus-editor-panel__reason' )
				.textContent
		).toBe( 'Pages are not chosen for market pages.' );
		const choice = button( 'Choose market pages', row( 'de-at' ) );
		expect( choice.getAttribute( 'href' ) ).toBe(
			'/wp-admin/admin.php?page=settings#market-pages'
		);
		// The status, why, and then the step that fits.
		expect(
			[ ...row( 'de-at' ).children ].map( ( item ) => item.className )
		).toEqual( [
			'sitechorus-editor-panel__name',
			'sitechorus-editor-panel__meta',
			'sitechorus-editor-panel__reason',
			'sitechorus-editor-panel__meta',
			'sitechorus-editor-panel__action',
		] );
		expect( row( 'de-at' ).children[ 3 ].contains( choice ) ).toBe( true );
		act( () => root.unmount() );
		root = null;
		container.remove();

		serve( {
			'GET /sitechorus/v1/content/post/41': page( shown ),
			'POST /sitechorus/v1/content/post/41/market-page': () => {
				throw apiError(
					'sitechorus_not_a_market',
					'German (Austria) does not show market pages.'
				);
			},
		} );
		await show( MARKET );
		await click( button( 'Leave out of German (Austria)' ) );
		expect( notice() ).toBe(
			'German (Austria) does not show market pages.'
		);
		expect(
			row( 'de-at' ).querySelector( '.sc-chip--info' ).textContent
		).toBe( 'Market page' );
		expect( button( 'Leave out of German (Austria)' ).disabled ).toBe(
			false
		);
	} );

	test( 'the link search asks for market pages only in a language that shows them', async () => {
		jest.useFakeTimers();
		const unlinked = {
			...original( {
				de: member(),
				en: member(),
				'de-at': member( { id: 41, role: null, status: null } ),
			} ),
			edition: 'de-at',
			group: null,
			role: null,
			type: 'page',
		};
		apiFetch.respond( ( request ) => {
			if ( request.path === '/sitechorus/v1/content/post/41' ) {
				return unlinked;
			}
			return { items: [] };
		} );
		await show( { ...MARKET, postEdition: 'de-at' } );
		await click( button( 'Link to an existing page…' ) );
		await wait( SEARCH_DELAY_MS );
		const searched = sent().filter( ( line ) =>
			line.startsWith( 'GET /sitechorus/v1/content?' )
		);
		expect(
			searched.map( ( line ) =>
				new window.URLSearchParams( line.split( '?' )[ 1 ] ).get(
					'status'
				)
			)
		).toEqual( [ 'missing', 'left_untranslated', 'market_page' ] );
	} );
} );

describe( 'adapted versions, one language only, and equivalents', () => {
	// German at the root, German (Austria) with market details, and English.
	const MARKETS = {
		...CONFIG,
		postType: 'page',
		editions: [
			edition( 'de', 'German', { language: 'de-DE', main: true } ),
			edition( 'en', 'English', { language: 'en-GB' } ),
			edition( 'de-at', 'German (Austria)', {
				language: 'de-AT',
				market: true,
			} ),
		],
		markets: [ 'de-at' ],
		typeName: 'Pages',
		hasMarkets: true,
		// jsdom follows only addresses on the same page.
		urls: { ...CONFIG.urls, edit: '#edit-{id}' },
	};
	const austria = { id: 'de-at', name: 'German (Austria)', market: true };
	const context = {
		edition: 'de-at',
		originalId: 41,
		urls: CONFIG.urls,
	};
	const adapted = ( more = {} ) =>
		member( { id: 98, role: 'adaptation', source: 'manual', ...more } );
	const marketPage = member( {
		status: 'market_page',
		url: 'https://example.com/at/tomaten/',
	} );
	const onlyHere = member( {
		status: 'left_untranslated',
		left_untranslated_by: 'market_only',
	} );
	const page = ( members, more = {} ) => ( {
		...original(),
		type: 'page',
		equivalents: {},
		members: {
			de: member( { id: 41, role: 'original', status: null } ),
			en: member( { id: 88, status: 'up_to_date', source: 'manual' } ),
			'de-at': marketPage,
			...members,
		},
		...more,
	} );
	const alone = ( more = {}, members = {} ) =>
		page(
			{
				de: member( { id: 41, role: null, status: null } ),
				en: member(),
				'de-at': member(),
				...members,
			},
			{ group: null, role: null, ...more }
		);

	afterEach( () => {
		window.location.hash = '';
	} );

	test( 'a language with market details offers Adapt… on its page without a version', () => {
		expect( adaptAction( austria ) ).toEqual( {
			adapt: 'de-at',
			label: 'Adapt…',
			hint: 'for German (Austria)',
		} );
		const links = ( state, entry, more = {}, language = austria ) =>
			rowActions( state, entry, { ...context, ...more }, language ).links;
		expect( links( 'missing', member() ) ).toEqual( [
			adaptAction( austria ),
		] );
		expect( links( 'market_page', marketPage ) ).toEqual( [
			adaptAction( austria ),
			marketAction( austria, false ),
		] );
		const leftOut = member( { status: 'left_untranslated' } );
		[
			{ market_reason: 'left_out' },
			{ market_reason: 'type' },
			{ market_reason: 'address' },
			{
				market_reason: 'address',
				taken_by: { kind: 'post', id: 57, title: 'Kontakt' },
			},
		].forEach( ( reason ) => {
			expect(
				links( 'not_in_market', { ...leftOut, ...reason } )
			).toEqual( [ adaptAction( austria ) ] );
		} );

		// Not where it stays out on purpose, has a version, or the language is no market.
		expect( links( 'left_untranslated', leftOut ) ).toEqual( [] );
		expect( links( 'market_only', onlyHere ) ).toEqual( [] );
		expect(
			links( 'missing', member(), {}, { id: 'en', name: 'English' } )
		).toEqual( [] );
	} );

	test( 'an outdated adapted version leads to What changed, never to an update', () => {
		const { action, links, note } = rowActions(
			'outdated',
			adapted( {
				status: 'outdated',
				changed_parts: 2,
				auto_update_queued: true,
			} ),
			context,
			austria
		);
		expect( action ).toEqual( {
			url: '/wp-admin/admin.php?page=sitechorus-changes&kind=post&id=41&edition=de-at',
			label: 'What changed',
			hint: 'in German (Austria)',
		} );
		expect( links.map( ( link ) => link.label ) ).toEqual( [
			'Open',
			'Side by side',
		] );
		expect( note ).toBeUndefined();
		expect( roleName( 'adaptation' ) ).toBe( 'Adapted version' );
		expect( roleName( 'translation' ) ).toBe( '' );
	} );

	test( 'a post kept in one language names it in every other one', () => {
		expect( memberState( onlyHere ) ).toBe( 'market_only' );
		expect( chipOf( 'market_only', null, 'German (Austria)' ) ).toEqual( {
			label: 'Only in German (Austria)',
			tone: 'idle',
			dashed: true,
			busy: false,
		} );
		expect(
			rowActions( 'market_only', onlyHere, context, austria ).action
		).toMatchObject( { translate: true, label: 'Translate…' } );
	} );

	test( 'what a post can become depends on its versions and on the site', () => {
		const version = {
			...page(),
			id: 98,
			edition: 'de-at',
			role: 'translation',
			source_id: 41,
		};
		expect( roleAction( version, MARKETS ) ).toEqual( {
			role: 'adaptation',
			label: 'Make it an adapted version',
		} );
		expect(
			roleAction( { ...version, role: 'adaptation' }, MARKETS )
		).toEqual( { role: 'translation', label: 'Make it a translation' } );
		expect( roleAction( alone( { edition: 'de-at' } ), MARKETS ) ).toEqual(
			{
				role: 'market_only',
				label: 'Keep only in German (Austria)',
			}
		);
		expect(
			roleAction( alone( { role: 'market_only' } ), MARKETS )
		).toEqual( { role: null, label: 'Allow other languages again' } );
		// An original has versions, and a site without a market has no such roles.
		expect( roleAction( page(), MARKETS ) ).toBeNull();
		expect(
			roleAction( version, { ...MARKETS, hasMarkets: false } )
		).toBeNull();
	} );

	test( 'the pre-publish check names adapted versions apart from the updates', () => {
		const detail = page( {
			en: member( { id: 88, status: 'up_to_date', origin: 'human' } ),
			'de-at': adapted( {
				status: 'up_to_date',
				// Its text came from a run, but nothing updates an adapted version.
				origin: 'machine:wordpress-ai',
			} ),
		} );
		expect( prePublishSentences( detail, MARKETS ) ).toEqual( [
			'The English and German (Austria) versions are marked outdated when you publish this.',
			'Update English afterwards with "Update…" in the Translations panel.',
			'German (Austria) is an adapted version: check What changed afterwards.',
		] );
	} );

	test( 'the row shows the role next to the chip', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': page( {
				'de-at': adapted( { status: 'outdated', changed_parts: 3 } ),
			} ),
		} );
		await show( MARKETS );
		const at = row( 'de-at' );
		expect(
			at.querySelector( '.sitechorus-editor-panel__role' ).textContent
		).toBe( 'Adapted version' );
		expect( at.querySelector( '.sc-chip--warn' ).textContent ).toBe(
			'Outdated · 3 parts'
		);
		expect( button( 'What changed', at ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/admin.php?page=sitechorus-changes&kind=post&id=41&edition=de-at'
		);
		expect( button( 'Update…', at ) ).toBeUndefined();
		expect(
			row( 'en' ).querySelector( '.sitechorus-editor-panel__role' )
		).toBeNull();
	} );

	test( 'Adapt… previews the copy, then makes the draft and opens it', async () => {
		const posts = [];
		serve( {
			'GET /sitechorus/v1/content/post/41': page(),
			'POST /sitechorus/v1/content/post/41/translations': ( request ) => {
				posts.push( request.data );
				return {
					post_id: request.data.dry_run ? null : 98,
					summary: [
						'Make a draft adapted version of "Tomaten richtig gießen" for German (Austria).',
						'Changes of the German page will show on What changed, but nothing updates it automatically.',
					],
				};
			},
		} );
		await show( MARKETS );

		const opener = button( 'Adapt…', row( 'de-at' ) );
		expect( opener.textContent ).toBe( 'Adapt… for German (Austria)' );
		opener.focus();
		await click( opener );
		let dialog = container.querySelector( '[role="dialog"]' );
		expect( dialog.getAttribute( 'aria-label' ) ).toBe(
			'Adapt for German (Austria)?'
		);
		expect( posts ).toEqual( [
			{ edition: 'de-at', role: 'adaptation', dry_run: true },
		] );
		expect( dialog.querySelector( '[role="status"]' ).textContent ).toBe(
			'Make a draft adapted version of "Tomaten richtig gießen" for German (Austria). Changes of the German page will show on What changed, but nothing updates it automatically.'
		);

		// Cancel makes nothing, and the focus goes back.
		await click( button( 'Cancel', dialog ) );
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( document.activeElement ).toBe( opener );
		expect( posts ).toHaveLength( 1 );

		await click( opener );
		dialog = container.querySelector( '[role="dialog"]' );
		await click( button( 'Make a draft', dialog ) );
		expect( posts[ 2 ] ).toEqual( {
			edition: 'de-at',
			role: 'adaptation',
		} );
		expect( window.location.hash ).toBe( '#edit-98' );
	} );

	test( 'a refused Adapt… says why and makes nothing', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': page(),
			'POST /sitechorus/v1/content/post/41/translations': () => {
				throw apiError(
					'sitechorus_edition_taken',
					'This page already has a German (Austria) version.'
				);
			},
		} );
		await show( MARKETS );
		await click( button( 'Adapt…', row( 'de-at' ) ) );
		const dialog = container.querySelector( '[role="dialog"]' );
		expect( notice() ).toBe(
			'This page already has a German (Austria) version.'
		);
		expect( button( 'Make a draft', dialog ).disabled ).toBe( true );
	} );

	test( 'More turns a translation into an adapted version and back', async () => {
		const own = ( role ) => ( {
			...page( {
				'de-at': adapted( { role, status: 'up_to_date' } ),
			} ),
			id: 41,
			edition: 'de-at',
			role,
			source_id: 7,
		} );
		let detail = own( 'translation' );
		const posts = [];
		serve( {
			'GET /sitechorus/v1/content/post/41': () => detail,
			'GET /sitechorus/v1/content/post/7': { title: 'Tomaten' },
			'POST /sitechorus/v1/content/post/41/role': ( request ) => {
				posts.push( request.data );
				detail = own( request.data.role );
				return {
					summary:
						request.data.role === 'adaptation'
							? [
									'Made the German (Austria) version of "Tomaten" an adapted version.',
									'Runs no longer update it.',
								]
							: [ 'Made it a translation again.' ],
				};
			},
		} );
		await show( MARKETS );
		const more = container.querySelector(
			'details.sitechorus-editor-panel__more'
		);
		const said = more.querySelector( '[role="status"]' );
		expect( said.textContent ).toBe( '' );

		const change = button( 'Make it an adapted version', more );
		change.focus();
		await click( change );
		expect( posts ).toEqual( [ { role: 'adaptation' } ] );
		expect( said.textContent ).toBe(
			'Made the German (Austria) version of "Tomaten" an adapted version. Runs no longer update it.'
		);
		// The same button now leads back, and keeps the focus.
		expect( change.textContent ).toBe( 'Make it a translation' );
		expect( document.activeElement ).toBe( change );
		const line = container.querySelector(
			'.sitechorus-editor-panel__language'
		);
		expect( line.textContent ).toContain(
			'German (Austria) version of "Tomaten"'
		);
		expect(
			line.querySelector( '.sitechorus-editor-panel__role' ).textContent
		).toBe( 'Adapted version' );

		await click( change );
		expect( posts[ 1 ] ).toEqual( { role: 'translation' } );
		expect( said.textContent ).toBe( 'Made it a translation again.' );
		expect( button( 'Unlink', more ) ).toBeDefined();
	} );

	test( 'More keeps a post without versions only in its own language', async () => {
		const only = { en: onlyHere, 'de-at': onlyHere };
		let detail = alone();
		const posts = [];
		serve( {
			'GET /sitechorus/v1/content/post/41': () => detail,
			'POST /sitechorus/v1/content/post/41/role': ( request ) => {
				posts.push( request.data );
				detail = request.data.role
					? alone( { role: 'market_only' }, only )
					: alone();
				return { summary: [ '"Tomaten" is only in German now.' ] };
			},
		} );
		await show( MARKETS );
		const keep = button( 'Keep only in German' );
		await click( keep );
		expect( posts ).toEqual( [ { role: 'market_only' } ] );
		expect(
			row( 'de-at' ).querySelector( '.sc-chip--dashed' ).textContent
		).toBe( 'Only in German' );
		expect( button( 'Adapt…' ) ).toBeUndefined();
		expect(
			container.querySelector(
				'.sitechorus-editor-panel__language .sc-chip'
			).textContent
		).toBe( 'Only in German' );
		expect( keep.textContent ).toBe( 'Allow other languages again' );
		// It can still become a version of another page.
		expect( button( 'Link to an existing page…' ) ).toBeDefined();

		await click( keep );
		expect( posts[ 1 ] ).toEqual( { role: null } );
		expect( keep.textContent ).toBe( 'Keep only in German' );
	} );

	test( 'a refused change of role shows the API’s sentence', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': alone(),
			'POST /sitechorus/v1/content/post/41/role': () => {
				throw apiError(
					'sitechorus_has_versions',
					'The page has versions in other languages.'
				);
			},
		} );
		await show( MARKETS );
		await click( button( 'Keep only in German' ) );
		expect( notice() ).toBe( 'The page has versions in other languages.' );
		expect( button( 'Keep only in German' ).disabled ).toBe( false );
	} );

	test( 'equivalents count where the post has neither a version nor a market page', () => {
		const shop = { id: 60, title: 'Shop B', status: 'publish', url: '/b/' };
		const detail = alone(
			{ equivalents: { 'de-at': shop } },
			{ en: member( { id: 88, status: 'draft' } ) }
		);
		expect(
			equivalentRows( detail, MARKETS ).map( ( entry ) => [
				entry.edition.id,
				entry.equivalent,
			] )
		).toEqual( [ [ 'de-at', shop ] ] );
		expect( equivalentRows( page(), MARKETS ) ).toEqual( [] );
		expect(
			equivalentRows( alone( {}, { en: onlyHere } ), MARKETS ).map(
				( entry ) => [ entry.edition.id, entry.equivalent ]
			)
		).toEqual( [
			[ 'en', null ],
			[ 'de-at', null ],
		] );
	} );

	test( 'an equivalent is found by search, set, changed and removed', async () => {
		jest.useFakeTimers();
		let detail = alone();
		const puts = [];
		const searches = [];
		apiFetch.respond( ( request ) => {
			if ( request.path.startsWith( '/sitechorus/v1/content?' ) ) {
				searches.push( request.path );
				return {
					items: [ { id: 60, title: 'Shop B', edition: 'de-at' } ],
				};
			}
			if ( request.method === 'PUT' ) {
				puts.push( [ request.path, request.data ] );
				const id = request.data[ 'de-at' ];
				detail = alone( {
					equivalents: id
						? {
								'de-at': {
									id,
									title: 'Shop B',
									status: 'draft',
									url: null,
								},
							}
						: {},
				} );
				return {
					summary: id
						? [ 'Set "Shop B" as the equivalent.' ]
						: [ 'Removed the equivalent.' ],
				};
			}
			return detail;
		} );
		await show( MARKETS );

		const section = container.querySelector(
			'details.sitechorus-editor-panel__equivalents'
		);
		expect( section.open ).toBe( false );
		expect( section.querySelector( 'summary' ).textContent ).toBe(
			'Equivalent in other languages'
		);
		const line = section.querySelector( 'li[data-edition="de-at"]' );
		const choose = button( 'Choose…', line );
		expect( choose.textContent ).toBe(
			'Choose… the equivalent in German (Austria)'
		);
		await click( choose );
		const dialog = container.querySelector( '[role="dialog"]' );
		expect( dialog.getAttribute( 'aria-label' ) ).toBe(
			'Choose the equivalent in German (Austria)'
		);
		await wait( SEARCH_DELAY_MS );
		expect( searches ).toEqual( [
			'/sitechorus/v1/content?kind=post&post_type=page&edition=de-at&limit=20',
		] );
		await click( button( 'Shop B', dialog ) );
		expect( puts ).toEqual( [
			[ '/sitechorus/v1/content/post/41/equivalents', { 'de-at': 60 } ],
		] );

		// The dialog is gone, the line names the page, and its action has the focus.
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( button( 'Shop B', line ).getAttribute( 'href' ) ).toBe(
			'#edit-60'
		);
		expect( line.textContent ).toContain( 'Not published yet' );
		expect( document.activeElement ).toBe( button( 'Change', line ) );
		expect( section.querySelector( '[role="status"]' ).textContent ).toBe(
			'Set "Shop B" as the equivalent.'
		);

		await click( button( 'Remove', line ) );
		expect( puts[ 1 ][ 1 ] ).toEqual( { 'de-at': null } );
		expect( document.activeElement ).toBe( button( 'Choose…', line ) );
		expect( section.querySelector( '[role="status"]' ).textContent ).toBe(
			'Removed the equivalent.'
		);
		expect( button( 'Remove', line ) ).toBeUndefined();
	} );

	test( 'the section is open when an equivalent is set, and a refusal stays in the dialog', async () => {
		jest.useFakeTimers();
		apiFetch.respond( ( request ) => {
			if ( request.path.startsWith( '/sitechorus/v1/content?' ) ) {
				return { items: [ { id: 61, title: '', edition: 'de-at' } ] };
			}
			if ( request.method === 'PUT' ) {
				throw apiError(
					'sitechorus_invalid_parameter',
					'Post 61 is in German, not German (Austria).',
					400
				);
			}
			return alone( {
				equivalents: {
					'de-at': { id: 60, title: null, status: null, url: null },
				},
			} );
		} );
		await show( MARKETS );
		const section = container.querySelector(
			'details.sitechorus-editor-panel__equivalents'
		);
		expect( section.open ).toBe( true );
		// A page the person may not read has no title and no link.
		expect( section.textContent ).toContain( 'Page 60' );
		expect( button( 'Page 60', section ) ).toBeUndefined();

		await click( button( 'Change', section ) );
		await wait( SEARCH_DELAY_MS );
		const dialog = container.querySelector( '[role="dialog"]' );
		await click( button( '(no title)', dialog ) );
		expect( notice() ).toBe(
			'Post 61 is in German, not German (Austria).'
		);
		expect( container.querySelector( '[role="dialog"]' ) ).not.toBeNull();
	} );

	test( 'an equivalent the person may not edit leads to its page, or is plain text without one', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': alone( {
				equivalents: {
					en: {
						id: 70,
						title: 'Shop C',
						status: 'publish',
						url: null,
						editable: false,
					},
					'de-at': {
						id: 60,
						title: 'Shop B',
						status: 'publish',
						url: 'https://example.com/at/shop-b/',
						editable: false,
					},
				},
			} ),
		} );
		await show( MARKETS );
		const section = container.querySelector(
			'details.sitechorus-editor-panel__equivalents'
		);

		const market = section.querySelector( 'li[data-edition="de-at"]' );
		expect( button( 'Shop B', market ).getAttribute( 'href' ) ).toBe(
			'https://example.com/at/shop-b/'
		);

		const english = section.querySelector( 'li[data-edition="en"]' );
		expect( button( 'Shop C', english ) ).toBeUndefined();
		expect( english.textContent ).toContain( 'Shop C' );
		expect( english.textContent ).not.toContain( 'Not published yet' );
		expect( button( 'Change', english ).textContent ).toBe(
			'Change the equivalent in English'
		);
		expect( button( 'Remove', english ).textContent ).toBe(
			'Remove the equivalent in English'
		);
	} );

	test( 'a site without a market shows none of it', async () => {
		const plain = {
			...MARKETS,
			hasMarkets: false,
			markets: [],
			editions: MARKETS.editions.map( ( entry ) => ( {
				...entry,
				market: false,
			} ) ),
		};
		serve( { 'GET /sitechorus/v1/content/post/41': alone() } );
		await show( plain );
		expect( container.textContent ).not.toContain( 'Adapt' );
		expect( container.textContent ).not.toContain( 'Keep only in' );
		expect( container.textContent ).not.toContain( 'Equivalent' );
		expect( container.querySelector( 'details' ) ).toBeNull();
	} );

	test( 'people who may not translate see the role and the one language', async () => {
		await show( {
			...MARKETS,
			canTranslate: false,
			readOnly: {
				rows: [
					{
						edition: 'de-at',
						status: 'outdated',
						role: 'adaptation',
					},
					{
						edition: 'en',
						status: 'market_only',
						role: null,
						original: 'German',
					},
				],
			},
		} );
		expect( row( 'de-at' ).textContent ).toBe(
			'German (Austria)Adapted versionOutdated'
		);
		expect( row( 'en' ).textContent ).toBe( 'EnglishOnly in German' );
		expect( sent() ).toEqual( [] );
	} );
} );

describe( 'unlinking', () => {
	test( 'asks first, then deletes the membership and reads the post again', async () => {
		let detail = original();
		const deletes = [];
		apiFetch.respond( ( request ) => {
			if ( request.method === 'DELETE' ) {
				deletes.push( request.path );
				detail = {
					...original(),
					group: null,
					role: null,
				};
				return { removed: true };
			}
			return detail;
		} );
		await show();

		const more = container.querySelector(
			'details.sitechorus-editor-panel__more'
		);
		expect( more.querySelector( 'summary' ).textContent ).toBe( 'More' );
		await click( button( 'Unlink', more ) );
		let dialog = container.querySelector( '[role="dialog"]' );
		expect( dialog.textContent ).toContain(
			'Unlink this page from its translations? Both stay as they are; they only stop being versions of each other.'
		);
		await click( button( 'Cancel', dialog ) );
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( deletes ).toEqual( [] );

		await click( button( 'Unlink', more ) );
		dialog = container.querySelector( '[role="dialog"]' );
		await click( button( 'Unlink', dialog ) );
		expect( deletes ).toEqual( [
			'/sitechorus/v1/groups/01JCGROUP/members/post/41',
		] );
		expect( container.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( button( 'Link to an existing page…' ) ).toBeDefined();
	} );
} );

describe( 'errors', () => {
	test( 'a failed first load asks to reload', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': () => {
				throw apiError( 'internal_error', 'Something broke.', 500 );
			},
		} );
		await show();
		expect( notice() ).toBe(
			'The translations could not be loaded. Reload the page.'
		);
		expect( container.querySelector( 'li' ) ).toBeNull();
	} );

	test( 'an expired login asks to log in again', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': () => {
				throw apiError(
					'rest_cookie_invalid_nonce',
					'Cookie check failed',
					403
				);
			},
		} );
		await show();
		expect( notice() ).toBe(
			'Your login expired. Reload the page and log in again.'
		);
	} );

	test( 'a 401 on an action asks to log in again', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': original(),
			'DELETE /sitechorus/v1/groups/01JCGROUP/members/post/41': () => {
				throw apiError( 'rest_forbidden', 'Sorry.', 401 );
			},
		} );
		await show();
		await click( button( 'Unlink' ) );
		const dialog = container.querySelector( '[role="dialog"]' );
		await click( button( 'Unlink', dialog ) );
		expect( notice() ).toBe(
			'Your login expired. Reload the page and log in again.'
		);
	} );
} );

describe( 'the canvas language', () => {
	test( 'goes on the canvas iframe’s document', () => {
		const frame = document.createElement( 'iframe' );
		frame.name = 'editor-canvas';
		document.body.appendChild( frame );
		expect( applyCanvasLanguage( 'ar', 'rtl' ) ).toBe( frame );
		const inner = frame.contentDocument;
		expect( inner.documentElement.getAttribute( 'lang' ) ).toBe( 'ar' );
		expect( inner.documentElement.getAttribute( 'dir' ) ).toBe( 'rtl' );
		expect( inner.body.getAttribute( 'lang' ) ).toBe( 'ar' );
		expect( document.documentElement.getAttribute( 'lang' ) ).not.toBe(
			'ar'
		);
	} );

	test( 'goes on the content wrappers without an iframe', () => {
		document.body.innerHTML =
			'<div class="editor-styles-wrapper"></div><div class="editor-styles-wrapper"></div>';
		expect( applyCanvasLanguage( 'de-DE', 'ltr' ) ).toBeNull();
		document
			.querySelectorAll( '.editor-styles-wrapper' )
			.forEach( ( wrapper ) => {
				expect( wrapper.getAttribute( 'lang' ) ).toBe( 'de-DE' );
				expect( wrapper.getAttribute( 'dir' ) ).toBe( 'ltr' );
			} );
	} );

	test( 'follows a change of language and a canvas that appears later', async () => {
		let current = { language: 'de-DE', direction: 'ltr' };
		const watcher = watchCanvasLanguage( () => current );
		const frame = document.createElement( 'iframe' );
		frame.name = 'editor-canvas';
		document.body.appendChild( frame );
		await new Promise( ( resolve ) =>
			window.requestAnimationFrame( () =>
				window.requestAnimationFrame( resolve )
			)
		);
		expect(
			frame.contentDocument.documentElement.getAttribute( 'lang' )
		).toBe( 'de-DE' );

		current = { language: 'ar', direction: 'rtl' };
		watcher.refresh();
		const html = frame.contentDocument.documentElement;
		expect( html.getAttribute( 'dir' ) ).toBe( 'rtl' );

		// The editor sets the canvas document's direction as it loads.
		html.setAttribute( 'dir', 'ltr' );
		await new Promise( ( resolve ) =>
			window.requestAnimationFrame( () =>
				window.requestAnimationFrame( resolve )
			)
		);
		expect( html.getAttribute( 'dir' ) ).toBe( 'rtl' );
		watcher.stop();
	} );

	test( 'a changed language reaches the canvas from the panel', async () => {
		serve( {
			'GET /sitechorus/v1/content/post/41': {
				...original(),
				group: null,
				role: null,
			},
			'PATCH /sitechorus/v1/content/post/41': {
				action: 'assign_edition',
			},
		} );
		const showEdition = jest.fn();
		function Harness() {
			const translations = useTranslations( CONFIG );
			return (
				<TranslationsPanel
					config={ CONFIG }
					translations={ translations }
					onEdition={ showEdition }
				/>
			);
		}
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
		await act( async () => root.render( <Harness /> ) );
		await flush();
		expect( showEdition ).toHaveBeenLastCalledWith( 'de' );

		await click( button( 'Change' ) );
		const select = container.querySelector( 'select' );
		await act( async () => {
			select.value = 'ar';
			select.dispatchEvent(
				new window.Event( 'change', { bubbles: true } )
			);
		} );
		await click( button( 'Save' ) );
		expect( showEdition ).toHaveBeenCalledWith( 'ar' );
	} );

	test( 'addresses get their placeholders filled', () => {
		expect(
			fillUrl( '/x?id={id}&edition={edition}&keep={other}', {
				id: 41,
				edition: 'pt br',
			} )
		).toBe( '/x?id=41&edition=pt%20br&keep={other}' );
	} );
} );
