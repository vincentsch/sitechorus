/**
 * The Translate dialog: the order and readiness of the sources, the
 * estimate and when it refreshes, the primary button's label per
 * selection, progress with a line per finished item, By hand's own copies,
 * and each problem in the callout.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { resetLocaleData, setLocaleData } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	TranslateDialog,
	ESTIMATE_LIFETIME_MS,
	POLL_MS,
} from '../../assets/src/translate/dialog';
import {
	adaptedSentence,
	collapseTerms,
	creditsProblem,
	directPairs,
	freeRunLabels,
	imagesSentence,
	leftOutSentence,
	lineSentence,
	notReadyFrom,
	retryRequest,
	progressShares,
	runSummary,
	withUnpublished,
	orderSources,
	preselect,
	primaryLabel,
	problemFrom,
	runningPhrase,
	sourceHelp,
	sourceLink,
	thenLines,
	updatesOnly,
	whatSentence,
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
const AI = {
	id: 'wordpress-ai',
	label: 'WordPress AI',
	ready: null,
	reason: 'not_checked',
	paid: true,
	runnable: true,
};
const AGENT = {
	id: 'agent',
	label: 'Coding agent',
	ready: true,
	paid: false,
	runnable: false,
};
const OTHER = {
	id: 'deepl',
	label: 'DeepL',
	ready: false,
	reason: 'no_key',
	next_step: 'Add your key in Translation sources.',
	paid: true,
	runnable: true,
};

const CONFIG = {
	editions: {
		en: { name: 'English', live: false, rule: 'publish' },
		fr: { name: 'French', live: true, rule: 'draft' },
	},
	main: 'de',
	choices: { source: '', status: {} },
	directCopies: 20,
	canManage: true,
	urls: {
		jobs: '/wp-admin/admin.php?page=sitechorus-jobs',
		job: '/wp-admin/admin.php?page=sitechorus-jobs&job=',
		translations: '/wp-admin/admin.php?page=sitechorus-translations',
		settings: '/wp-admin/admin.php?page=sitechorus-settings',
		aiSettings: '/wp-admin/options-connectors.php',
		editPost: '/wp-admin/post.php?action=edit&post=',
		editTerm: '/wp-admin/term.php',
	},
};

/**
 * An estimate as `POST /jobs/estimate` answers.
 *
 * @param {Object} more Fields to change.
 * @return {Object} Estimate.
 */
function estimate( more = {} ) {
	return {
		id: '01JD5A7K3Q8R2M4N6P8S0T2V4W',
		words: 9800,
		segments: 310,
		cost: null,
		unit: 'words',
		paid: true,
		kept: 0,
		posts: 12,
		terms: 0,
		items: { total: 12, create: 12, update: 0 },
		sentence:
			'12 posts, about 9,800 words. Runs with your key; WordPress AI does not report a price.',
		...more,
	};
}

/**
 * An API error as api-fetch rejects with it.
 *
 * @param {string} code    Code.
 * @param {string} message Sentence.
 * @param {Object} data    Data.
 * @return {Object} Error.
 */
function apiError( code, message, data = {} ) {
	return { code, message, data: { status: 409, ...data } };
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

async function show( request, config = CONFIG, onRetry = null ) {
	const onClose = jest.fn();
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
	await act( async () => {
		root.render(
			<TranslateDialog
				request={ request }
				config={ config }
				onClose={ onClose }
				onRetry={ onRetry }
			/>
		);
	} );
	await flush();
	return onClose;
}

function primary() {
	return container.querySelector( 'button.is-primary' );
}

async function click( element ) {
	await act( async () => {
		element.click();
	} );
	await flush();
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
	jest.useRealTimers();
} );

describe( 'the rules', () => {
	test( 'sources come By hand, WordPress AI, others; not ready last; the agent never', () => {
		expect(
			orderSources( [ OTHER, AGENT, AI, MANUAL ] ).map(
				( source ) => source.id
			)
		).toEqual( [ 'manual', 'wordpress-ai', 'deepl' ] );
		expect(
			orderSources( [ { ...AI, ready: false }, MANUAL ] ).map(
				( source ) => source.id
			)
		).toEqual( [ 'manual', 'wordpress-ai' ] );
	} );

	test( 'the source asked for or used last is preselected, else a ready one that translates, else one not checked yet, else By hand', () => {
		const sources = orderSources( [ MANUAL, AI, OTHER ] );
		expect( preselect( sources, 'manual' ) ).toBe( 'manual' );
		expect( preselect( sources, '' ) ).toBe( 'wordpress-ai' );
		expect( preselect( sources, 'deepl' ) ).toBe( 'wordpress-ai' );
		expect(
			preselect( orderSources( [ MANUAL, { ...AI, ready: false } ] ), '' )
		).toBe( 'manual' );
		expect( preselect( sources, 'manual', 'wordpress-ai' ) ).toBe(
			'wordpress-ai'
		);
		expect( preselect( sources, 'manual', 'deepl' ) ).toBe( 'manual' );
		// A source known to be ready comes before one not checked yet.
		const ready = orderSources( [
			MANUAL,
			AI,
			{ ...OTHER, ready: true, reason: null },
		] );
		expect( preselect( ready, '' ) ).toBe( 'deepl' );
		expect( preselect( ready, 'wordpress-ai' ) ).toBe( 'wordpress-ai' );
	} );

	test( 'a source an estimate found not ready keeps the reason and the next step of the refusal', () => {
		const refusal = apiError(
			'sitechorus_source_unavailable',
			'WordPress AI is not ready, so nothing was started.',
			{
				details: { source: 'wordpress-ai', reason: 'no_ai_provider' },
				next_step: {
					text: "Connect an AI provider that writes text in WordPress's AI settings, then test the source again.",
				},
			}
		);
		const off = notReadyFrom( AI, refusal );
		expect( off ).toMatchObject( {
			id: 'wordpress-ai',
			ready: false,
			reason: 'no_ai_provider',
		} );
		expect( sourceHelp( off, 'English' ) ).toBe(
			"Connect an AI provider that writes text in WordPress's AI settings, then test the source again."
		);
		expect( sourceLink( off, CONFIG.urls ) ).toEqual( {
			url: '/wp-admin/options-connectors.php',
			label: 'Open WordPress AI settings',
		} );
		expect(
			notReadyFrom(
				AI,
				apiError( 'sitechorus_source_failed', 'No answer.' )
			)
		).toBeNull();
		// The same code without a readiness reason is about something else.
		expect(
			notReadyFrom(
				AI,
				apiError(
					'sitechorus_source_unavailable',
					'A new translation of this part comes from a translation source, so it is taken as a run, not settled directly.'
				)
			)
		).toBeNull();
	} );

	test( 'not ready sources say why and where to set them up', () => {
		const old = { ...AI, ready: false, reason: 'needs_wordpress_7' };
		expect( sourceHelp( old, 'English' ) ).toBe( 'Needs WordPress 7.0.' );
		expect( sourceLink( old, CONFIG.urls ) ).toBeNull();
		// WordPress 7.0 or later without the AI client: an update would not help, and no setting does.
		const missing = { ...AI, ready: false, reason: 'ai_unavailable' };
		expect( sourceHelp( missing, 'English' ) ).toBe(
			'Not available on this site.'
		);
		expect( sourceLink( missing, CONFIG.urls ) ).toBeNull();
		const off = {
			...AI,
			ready: false,
			reason: 'no_ai_provider',
			next_step: 'Connect an AI provider.',
		};
		expect( sourceLink( off, CONFIG.urls ) ).toEqual( {
			url: '/wp-admin/options-connectors.php',
			label: 'Open WordPress AI settings',
		} );
		expect( sourceHelp( OTHER, 'English', true ) ).toBe(
			'Add your key in Translation sources.'
		);
		expect( sourceLink( OTHER, { settings: '' } ) ).toBeNull();
		expect( sourceHelp( MANUAL, 'English' ) ).toContain(
			'Copies the originals into English as drafts.'
		);
	} );

	test( 'the primary label names the result per selection', () => {
		expect( primaryLabel( 'wordpress-ai', estimate() ) ).toBe(
			'Translate 12 posts'
		);
		expect( primaryLabel( 'manual', estimate() ) ).toBe( 'Copy 12 posts' );
		expect(
			primaryLabel(
				'wordpress-ai',
				estimate( { items: { total: 3, create: 0, update: 3 } } )
			)
		).toBe( 'Update 3 posts' );
		expect(
			primaryLabel(
				'manual',
				estimate( { items: { total: 3, create: 0, update: 3 } } )
			)
		).toBe( 'Update 3 posts' );
		expect( primaryLabel( 'wordpress-ai', null ) ).toBeNull();
	} );

	test( 'the buttons and the running line take their counted nouns from entries of their own', () => {
		// A language with cases declines the noun after a verb ("Перевести 1 страницу") but not in a heading ("1 страница"): here the object forms read in capitals.
		const objects = {};
		for ( const [ one, many ] of [
			[ '%s page', '%s pages' ],
			[ '%s post', '%s posts' ],
			[ '%s category', '%s categories' ],
			[ '%s tag', '%s tags' ],
			[ '%s category or tag', '%s categories and tags' ],
			[ '%s image', '%s images' ],
			[ '%s item', '%s items' ],
		] ) {
			objects[ `object of a verb\u0004${ one }` ] = [
				`%s ${ one.slice( 3 ).toUpperCase() }`,
				`%s ${ many.slice( 3 ).toUpperCase() }`,
			];
		}
		setLocaleData( objects, 'sitechorus' );
		try {
			const pages = estimate( {
				posts: 3,
				post_types: { page: 3 },
				items: { total: 3, create: 3, update: 0 },
				work_objects: 3,
				work_editions: 1,
			} );
			const languages = { ...pages, work_editions: 2 };
			const updates = {
				...pages,
				items: { total: 3, create: 0, update: 3 },
			};
			expect( primaryLabel( 'wordpress-ai', pages ) ).toBe(
				'Translate 3 PAGES'
			);
			expect( primaryLabel( 'wordpress-ai', languages ) ).toBe(
				'Translate 3 PAGES into 2 languages'
			);
			expect( primaryLabel( 'manual', pages ) ).toBe( 'Copy 3 PAGES' );
			expect( primaryLabel( 'wordpress-ai', updates ) ).toBe(
				'Update 3 PAGES'
			);
			expect(
				primaryLabel(
					'wordpress-ai',
					{ ...updates, work_editions: 2 },
					false,
					true
				)
			).toBe( 'Translate 3 PAGES again in 2 languages' );
			expect(
				primaryLabel(
					'wordpress-ai',
					estimate( {
						posts: 1,
						terms: 1,
						post_types: { post: 1 },
						taxonomies: { category: 1 },
						items: { total: 2, create: 2, update: 0 },
						work_objects: 2,
					} )
				)
			).toBe( 'Translate 2 ITEMS' );
			expect(
				freeRunLabels( {
					...pages,
					credits_missing: 0,
					free_run: {
						items: 1,
						total: 3,
						estimate: { id: 'free', post_types: { post: 1 } },
					},
				} ).primary
			).toBe( 'Translate 1 POST for free' );
			expect( runningPhrase( pages, 3 ) ).toBe( '3 PAGES' );
			expect( runningPhrase( null, 4 ) ).toBe( '4 ITEMS' );
			// The heading keeps the entries of the counts.
			expect(
				whatSentence(
					{ selection: { filter: { status: 'missing' } } },
					'French',
					pages
				)
			).toBe( 'Everything missing in French: 3 pages.' );
		} finally {
			resetLocaleData();
		}
	} );

	test( 'the primary label names what the run works on and the languages, as the estimate counts them', () => {
		// 60 posts into three languages are 180 work items, but 60 posts.
		const three = estimate( {
			posts: 60,
			post_types: { post: 60 },
			items: { total: 180, create: 180, update: 0 },
			work_objects: 60,
			work_editions: 3,
		} );
		expect( primaryLabel( 'wordpress-ai', three ) ).toBe(
			'Translate 60 posts into 3 languages'
		);
		expect( primaryLabel( 'manual', three ) ).toBe(
			'Copy 60 posts into 3 languages'
		);
		expect(
			primaryLabel(
				'wordpress-ai',
				estimate( {
					posts: 21,
					post_types: { page: 21 },
					items: { total: 21, create: 21, update: 0 },
					work_objects: 21,
					work_editions: 1,
				} )
			)
		).toBe( 'Translate 21 pages' );
		expect(
			primaryLabel(
				'wordpress-ai',
				estimate( {
					posts: 3,
					items: { total: 6, create: 0, update: 6 },
					work_objects: 3,
					work_editions: 2,
				} )
			)
		).toBe( 'Update 3 posts in 2 languages' );
		expect(
			primaryLabel(
				'manual',
				estimate( { items: { total: 1, create: 0, update: 0 } } )
			)
		).toBeNull();
		// Filling the texts of images makes no translation: updates that take images along stay updates, and count only the posts.
		expect(
			primaryLabel(
				'wordpress-ai',
				estimate( {
					posts: 3,
					media: 2,
					items: { total: 5, create: 2, update: 3 },
					media_items: 2,
					work_objects: 3,
					work_editions: 1,
				} )
			)
		).toBe( 'Update 3 posts' );
		// Images selected on their own are what the run translates.
		expect(
			primaryLabel(
				'wordpress-ai',
				estimate( {
					posts: 0,
					media: 2,
					items: { total: 2, create: 2, update: 0 },
					media_items: 2,
					work_objects: 2,
					work_editions: 1,
				} )
			)
		).toBe( 'Translate 2 images' );
		expect(
			primaryLabel(
				'wordpress-ai',
				estimate( {
					posts: 4,
					media: 2,
					items: { total: 6, create: 3, update: 3 },
					media_items: 2,
					work_objects: 4,
					work_editions: 1,
				} )
			)
		).toBe( 'Translate 4 posts' );
		// Translating again counts the posts too, with the languages when there are several.
		expect(
			primaryLabel(
				'wordpress-ai',
				estimate( {
					posts: 13,
					post_types: { page: 13 },
					items: { total: 26, create: 0, update: 26 },
					work_objects: 13,
					work_editions: 2,
				} ),
				false,
				true
			)
		).toBe( 'Translate 13 pages again in 2 languages' );
		// The first sentence uses the same words.
		expect(
			whatSentence(
				{
					selection: { filter: { status: 'missing' } },
					editions: [ 'de', 'fr', 'nl' ],
				},
				'German, French and Dutch',
				three
			)
		).toBe( 'Everything missing in German, French and Dutch: 60 posts.' );
	} );

	test( 'the heading and the button count what was selected, whatever the source', () => {
		const missing = {
			selection: { filter: { status: 'missing', edition: 'fr' } },
			editions: [ 'fr' ],
		};
		// 22 posts that use 2 images: WordPress AI takes the images along, By hand does not.
		const withImages = estimate( {
			posts: 22,
			post_types: { post: 22 },
			media: 2,
			media_items: 2,
			items: { total: 24, create: 24, update: 0 },
			work_objects: 22,
			work_editions: 1,
		} );
		const byHand = estimate( {
			posts: 22,
			post_types: { post: 22 },
			media: 0,
			media_items: 0,
			items: { total: 22, create: 22, update: 0 },
			work_objects: 22,
			work_editions: 1,
		} );
		expect( whatSentence( missing, 'French', withImages ) ).toBe(
			'Everything missing in French: 22 posts.'
		);
		expect( whatSentence( missing, 'French', byHand ) ).toBe(
			'Everything missing in French: 22 posts.'
		);
		expect( primaryLabel( 'wordpress-ai', withImages ) ).toBe(
			'Translate 22 posts'
		);
		expect( primaryLabel( 'manual', byHand ) ).toBe( 'Copy 22 posts' );
		expect( imagesSentence( withImages ) ).toBe(
			'Also the texts of 2 images these posts use.'
		);
		// A source without image texts takes none along, and says nothing about them.
		expect( imagesSentence( byHand ) ).toBe( '' );

		// One post with its featured image.
		const one = {
			selection: { objects: [ { kind: 'post', id: 41 } ] },
			title: 'Pricking out',
		};
		const onePost = estimate( {
			posts: 1,
			post_types: { post: 1 },
			media: 1,
			media_items: 1,
			items: { total: 2, create: 2, update: 0 },
			work_objects: 1,
			work_editions: 1,
		} );
		expect( whatSentence( one, 'French', onePost ) ).toBe(
			'"Pricking out" into French.'
		);
		expect( primaryLabel( 'wordpress-ai', onePost ) ).toBe(
			'Translate 1 post'
		);
		expect( imagesSentence( onePost ) ).toBe(
			'Also the texts of 1 image it uses.'
		);

		// Two types are named in the heading; the button says items.
		const twoTypes = estimate( {
			posts: 22,
			post_types: { post: 20, page: 2 },
			media: 3,
			items: { total: 25, create: 25, update: 0 },
			work_objects: 22,
			work_editions: 1,
		} );
		const listed = {
			selection: {
				objects: Array.from( { length: 22 }, ( _, index ) => ( {
					kind: 'post',
					id: index + 1,
				} ) ),
			},
		};
		expect( whatSentence( listed, 'French', twoTypes ) ).toBe(
			'20 posts and 2 pages into French.'
		);
		expect( primaryLabel( 'deepl', twoTypes ) ).toBe(
			'Translate 22 items'
		);
		expect( imagesSentence( twoTypes ) ).toBe(
			'Also the texts of 3 images they use.'
		);
		expect(
			imagesSentence(
				estimate( { posts: 4, post_types: { page: 4 }, media: 1 } )
			)
		).toBe( 'Also the texts of 1 image these pages use.' );

		// Three types or more are items in both places.
		const threeTypes = estimate( {
			posts: 5,
			post_types: { post: 3, page: 2 },
			terms: 1,
			taxonomies: { category: 1 },
			items: { total: 6, create: 6, update: 0 },
			work_objects: 6,
			work_editions: 1,
		} );
		expect( whatSentence( listed, 'French', threeTypes ) ).toBe(
			'6 items into French.'
		);
		expect( primaryLabel( 'wordpress-ai', threeTypes ) ).toBe(
			'Translate 6 items'
		);
	} );

	test( 'terms collapse into one line after the pages, failed terms keep theirs', () => {
		const lines = [
			{ key: 't1', kind: 'term', title: 'Garden' },
			{ key: 't2', kind: 'term', title: 'Kitchen' },
			{
				key: 't3',
				kind: 'term',
				title: 'Seeds',
				failed: true,
				message: 'No answer.',
			},
			{ key: 'p1', kind: 'post', title: 'Watering tomatoes' },
		];
		expect( collapseTerms( lines ).map( ( line ) => line.title ) ).toEqual(
			[ 'Seeds', 'Watering tomatoes', '2 categories and tags' ]
		);
		expect( collapseTerms( lines.slice( 1 ) ) ).toEqual( lines.slice( 1 ) );
	} );

	test( 'a finished line says what is missing in the copy', () => {
		expect( lineSentence( { title: 'About us', message: '' } ) ).toBe(
			'Done: About us'
		);
		expect(
			lineSentence( {
				title: 'About us',
				message: 'WordPress removed <iframe>.',
			} )
		).toBe( 'Done: About us. WordPress removed <iframe>.' );
		expect(
			lineSentence( {
				title: 'About us',
				failed: true,
				message: 'No answer.',
			} )
		).toBe( 'Failed: About us. No answer.' );
	} );

	test( 'the first sentence says what goes into which languages', () => {
		expect(
			whatSentence(
				{
					selection: { objects: [ { kind: 'post', id: 41 } ] },
					title: 'Tomaten richtig gießen',
				},
				'English and French',
				estimate()
			)
		).toBe( '"Tomaten richtig gießen" into English and French.' );
		expect(
			whatSentence(
				{ selection: { filter: { status: 'missing', edition: 'en' } } },
				'English',
				estimate( {
					posts: 160,
					post_types: { post: 160 },
					terms: 3,
					taxonomies: { category: 3 },
				} )
			)
		).toBe( 'Everything missing in English: 160 posts and 3 categories.' );
		expect(
			whatSentence(
				{
					selection: {
						objects: [
							{ kind: 'post', id: 1 },
							{ kind: 'post', id: 2 },
						],
					},
				},
				'English',
				null
			)
		).toBe( '2 items into English.' );
		expect(
			whatSentence(
				{ selection: { job_items_failed_of: '01JC' } },
				'',
				estimate( { items: { total: 2, create: 2, update: 0 } } )
			)
		).toBe( '2 failed items, in the languages they were translated into.' );
	} );

	test( 'before the estimate answers, the heading keeps the words it will have', () => {
		const two = {
			selection: {
				objects: [
					{ kind: 'post', id: 1 },
					{ kind: 'post', id: 2 },
				],
			},
			counts: { posts: 2, terms: 0, post_types: { post: 2 } },
		};
		// The Translations list names the types of the rows it opens the dialog with.
		expect( whatSentence( two, 'French', null ) ).toBe(
			'2 posts into French.'
		);
		expect(
			whatSentence(
				two,
				'French',
				estimate( {
					posts: 2,
					post_types: { post: 2 },
					media: 1,
					work_objects: 2,
				} )
			)
		).toBe( '2 posts into French.' );
		expect(
			whatSentence(
				{
					...two,
					counts: {
						posts: 1,
						terms: 1,
						post_types: { page: 1 },
						taxonomies: { post_tag: 1 },
					},
				},
				'French',
				null
			)
		).toBe( '1 page and 1 tag into French.' );
		// Counts that do not cover every selected object are not used.
		expect(
			whatSentence(
				{ ...two, counts: { posts: 1, post_types: { post: 1 } } },
				'French',
				null
			)
		).toBe( '2 items into French.' );
		// A selection by filter has no count until the estimate answers.
		expect(
			whatSentence(
				{ selection: { filter: { status: 'missing', edition: 'fr' } } },
				'French',
				null
			)
		).toBe( 'Everything missing in French.' );
		expect(
			whatSentence(
				{
					selection: {
						filter: { status: 'outdated', edition: 'fr' },
					},
				},
				'French',
				null
			)
		).toBe( 'Everything outdated in French.' );
	} );

	test( 'a selection by filter never reads "0 items" without its count', () => {
		const filtered = ( status ) => ( {
			selection: {
				filter: status ? { status, edition: 'de' } : { edition: 'de' },
			},
		} );
		// Until the estimate answers, and for good when it fails.
		expect( whatSentence( filtered( 'missing' ), 'German', null ) ).toBe(
			'Everything missing in German.'
		);
		expect( whatSentence( filtered( 'outdated' ), 'German', null ) ).toBe(
			'Everything outdated in German.'
		);
		// "Translate them again", the draft filter, the "All" chip and the decisions (no status).
		for ( const status of [ 'unknown_baseline', 'draft', 'any', '' ] ) {
			expect( whatSentence( filtered( status ), 'German', null ) ).toBe(
				'Everything selected, into German.'
			);
		}
		expect(
			whatSentence(
				filtered( 'draft' ),
				'German',
				estimate( { posts: 3, post_types: { post: 3 } } )
			)
		).toBe( '3 posts into German.' );
	} );

	test( 'a retry, theme and plugin texts and image texts by filter never read "0" without their count', () => {
		// Until the estimate answers, and for good when it fails.
		expect(
			whatSentence(
				{ selection: { job_items_failed_of: 'RUN' } },
				'German',
				null
			)
		).toBe(
			'The failed items of this run, in the languages they were translated into.'
		);
		expect(
			whatSentence(
				{ selection: { media: { filter: { status: 'missing' } } } },
				'German',
				null
			)
		).toBe( 'Image texts missing in German.' );
		expect(
			whatSentence(
				{
					selection: {
						strings: { filter: { status: 'untranslated' } },
					},
				},
				'German',
				null
			)
		).toBe( 'Everything untranslated in German: theme and plugin texts.' );
		expect(
			whatSentence(
				{ selection: { strings: { filter: { domain: 'birkenhof' } } } },
				'German',
				null
			)
		).toBe( 'Theme and plugin texts into German.' );
		// Texts chosen by ID have their count before the estimate.
		expect(
			whatSentence(
				{ selection: { strings: { ids: [ 4, 5 ] } } },
				'German',
				null
			)
		).toBe( '2 theme or plugin texts into German.' );
		// With their estimates, the counts are back.
		expect(
			whatSentence(
				{ selection: { job_items_failed_of: 'RUN' } },
				'German',
				estimate( { items: { total: 3, create: 0, update: 3 } } )
			)
		).toBe( '3 failed items, in the languages they were translated into.' );
		expect(
			whatSentence(
				{ selection: { media: { filter: { status: 'missing' } } } },
				'German',
				estimate( { media: 2 } )
			)
		).toBe( 'Image texts missing in German: 2 images.' );
		expect(
			whatSentence(
				{
					selection: {
						strings: { filter: { status: 'untranslated' } },
					},
				},
				'German',
				estimate( { strings: 7 } )
			)
		).toBe( 'Everything untranslated in German: 7 theme or plugin texts.' );
	} );

	test( 'the publish line follows the choice and the languages', () => {
		expect(
			thenLines(
				[ { name: 'English', live: false, rule: 'publish' } ],
				'publish',
				false
			)
		).toEqual( [
			'Translations are published right away. English is hidden, so only you see them.',
		] );
		expect(
			thenLines(
				[ { name: 'French', live: true, rule: 'draft' } ],
				'publish',
				true
			)
		).toEqual( [
			'Translations are published right away. French is live.',
			'Updates in French are saved as drafts for you to apply.',
		] );
		expect( thenLines( [], 'draft', false ) ).toEqual( [
			'Translations are saved as drafts.',
		] );
		expect( thenLines( [], '', false ) ).toEqual( [
			'Copies are saved as drafts.',
		] );
	} );

	test( 'a run that only updates says once what happens', () => {
		const update = estimate( {
			media_items: 0,
			items: { total: 2, create: 1, update: 1 },
		} );
		expect( updatesOnly( update ) ).toBe( false );
		// The new texts of an image are no new translation.
		expect( updatesOnly( { ...update, media_items: 1 } ) ).toBe( true );
		expect( updatesOnly( null ) ).toBe( false );

		const german = [ { name: 'German', live: true, rule: 'publish' } ];
		expect( thenLines( german, 'publish', true, false ) ).toEqual( [
			'Updates in German are published right away.',
		] );
		expect( thenLines( german, 'draft', true, false ) ).toEqual( [
			'Updates in German are published right away.',
		] );
		expect( thenLines( german, '', true, false ) ).toEqual( [
			'Updates in German are published right away.',
		] );
		expect( thenLines( german, '', true ) ).toEqual( [
			'Copies are saved as drafts.',
			'Updates in German are published right away.',
		] );
		expect( thenLines( german, 'publish', true ) ).toEqual( [
			'Translations are published right away. German is live.',
			'Updates in German are published right away.',
		] );
	} );

	test( 'each refusal is one problem with its next step', () => {
		const changed = problemFrom(
			apiError(
				'sitechorus_estimate_changed',
				'The content changed since the estimate.',
				{
					details: { new_estimate: estimate( { id: 'NEW' } ) },
				}
			),
			CONFIG.urls,
			true
		);
		expect( changed.tone ).toBe( 'warn' );
		expect( changed.estimate.id ).toBe( 'NEW' );

		const down = problemFrom(
			apiError(
				'sitechorus_source_failed',
				'WordPress AI did not answer.'
			),
			CONFIG.urls,
			true
		);
		expect( down ).toMatchObject( {
			tone: 'bad',
			retry: true,
			message: 'WordPress AI did not answer. Nothing was started.',
		} );

		const cap = problemFrom(
			apiError(
				'sitechorus_spending_cap_reached',
				'This run would pass your monthly cap of 50,000 words.'
			),
			CONFIG.urls,
			true
		);
		expect( cap.link ).toEqual( {
			url: CONFIG.urls.settings,
			label: 'Change the cap',
		} );
		expect( cap.blocks ).toBe( true );
		expect( cap.tone ).toBe( 'warn' );

		const language = problemFrom(
			apiError(
				'sitechorus_language_unsupported',
				'UnSpar does not translate into Finnish yet.',
				{
					next_step: { text: 'Choose another source.' },
				}
			),
			CONFIG.urls,
			false
		);
		expect( language.message ).toBe(
			'UnSpar does not translate into Finnish yet. Choose another source.'
		);

		expect(
			problemFrom(
				apiError( 'sitechorus_estimate_expired', 'Old.' ),
				CONFIG.urls,
				true
			).refresh
		).toBe( true );
	} );

	test( 'not enough credits comes from the estimate fields alone', () => {
		expect( creditsProblem( estimate() ) ).toBeNull();
		const short = creditsProblem(
			estimate( {
				cost: 4,
				unit: 'credits',
				available: 1,
				purchase_url: 'https://unspar.example/buy',
			} )
		);
		expect( short.message ).toBe( 'You need 3 more credits for this run.' );
		expect( short.link.label ).toBe( 'Buy credits' );
		expect( short.blocks ).toBe( true );
	} );

	test( 'By hand copies twenty items itself and makes a run of twenty-one', async () => {
		const objects = ( count ) =>
			Array.from( { length: count }, ( _, index ) => ( {
				kind: 'post',
				id: index + 1,
			} ) );

		expect(
			await directPairs(
				{
					selection: { objects: objects( 10 ) },
					editions: [ 'en', 'fr' ],
				},
				null,
				20
			)
		).toHaveLength( 20 );
		expect(
			await directPairs(
				{ selection: { objects: objects( 21 ) }, editions: [ 'en' ] },
				null,
				20
			)
		).toBeNull();

		const list = jest.fn( async () =>
			objects( 3 ).map( ( row ) => ( {
				...row,
				role: 'original',
				title: `Post ${ row.id }`,
			} ) )
		);
		const pairs = await directPairs(
			{
				selection: { filter: { status: 'missing' } },
				editions: [ 'en', 'fr' ],
			},
			list,
			20
		);
		expect( pairs ).toHaveLength( 6 );
		expect( list ).toHaveBeenCalledWith(
			{ status: 'missing', edition: 'en' },
			21
		);
		expect(
			await directPairs(
				{ selection: { job_items_failed_of: '01JC' } },
				list,
				20
			)
		).toBeNull();
	} );

	test( 'By hand leaves unpublished originals of a filter out unless they are included', async () => {
		const rows = [
			{ kind: 'post', id: 1, role: 'original', post_status: 'publish' },
			{ kind: 'post', id: 2, role: 'original', post_status: 'draft' },
			{ kind: 'term', id: 3, role: 'original', post_status: null },
		];
		const list = jest.fn( async () => rows );
		const left = await directPairs(
			{
				selection: { filter: { status: 'missing' } },
				editions: [ 'en' ],
			},
			list,
			20
		);
		expect( left.map( ( pair ) => pair.id ) ).toEqual( [ 1, 3 ] );

		const all = await directPairs(
			{
				selection: withUnpublished(
					{ filter: { status: 'missing' } },
					true
				),
				editions: [ 'en' ],
			},
			list,
			20
		);
		expect( all.map( ( pair ) => pair.id ) ).toEqual( [ 1, 2, 3 ] );
		expect( list ).toHaveBeenLastCalledWith(
			{ status: 'missing', edition: 'en' },
			21
		);
	} );

	test( 'By hand takes neither adapted versions nor posts kept in one language from a filter, only by name', async () => {
		const rows = [
			{ kind: 'post', id: 1, role: 'original' },
			{ kind: 'post', id: 2, role: 'translation' },
			{ kind: 'post', id: 3, role: 'adaptation' },
			{ kind: 'post', id: 4, role: 'market_only' },
			{ kind: 'post', id: 5, role: null },
		];
		const pairs = await directPairs(
			{
				selection: { filter: { status: 'left_untranslated' } },
				editions: [ 'en' ],
			},
			async () => rows,
			20
		);
		expect( pairs.map( ( pair ) => pair.id ) ).toEqual( [ 1, 5 ] );

		const named = await directPairs(
			{
				selection: { objects: [ { kind: 'post', id: 4 } ] },
				editions: [ 'en' ],
			},
			async () => rows,
			20
		);
		expect( named.map( ( pair ) => pair.id ) ).toEqual( [ 4 ] );
	} );

	test( 'a run that finished with failed items says so, and its retry keeps the source and options', () => {
		expect(
			runSummary( {
				summary: '1 of 2 done, 1 failed.',
				progress: { done: 2, total: 2 },
			} )
		).toBe( '1 of 2 done, 1 failed.' );
		expect( runSummary( { progress: { done: 2, total: 2 } } ) ).toBe(
			'2 of 2 done.'
		);
		// Its bar: what worked and what failed, each a share of all items.
		expect( progressShares( { done: 2, total: 2, failed: 1 } ) ).toEqual( {
			worked: '50%',
			failed: '50%',
		} );
		expect( progressShares( { done: 3, total: 4, failed: 0 } ) ).toEqual( {
			worked: '75%',
			failed: '',
		} );
		expect( progressShares( { done: 0, total: 0, failed: 0 } ) ).toEqual( {
			worked: '0%',
			failed: '',
		} );
		expect(
			retryRequest( {
				id: 'RUN1',
				editions: [ 'en' ],
				source: 'unspar',
				creation_status: 'publish',
				estimate: { quality: 'standard' },
			} )
		).toEqual( {
			selection: { job_items_failed_of: 'RUN1' },
			editions: [ 'en' ],
			source: 'unspar',
			options: { status: 'publish', quality: 'standard' },
		} );
		expect( leftOutSentence( { unpublished_left_out: 1 } ) ).toBe(
			'1 unpublished item left out.'
		);
		expect( leftOutSentence( { unpublished_left_out: 0 } ) ).toBe( '' );
		expect( adaptedSentence( { adapted_left_out: 1 } ) ).toBe(
			'1 adapted version is left to you.'
		);
		expect( adaptedSentence( { adapted_left_out: 2 } ) ).toBe(
			'2 adapted versions are left to you.'
		);
		expect( adaptedSentence( { adapted_left_out: 0 } ) ).toBe( '' );
		expect( adaptedSentence( null ) ).toBe( '' );
		expect( withUnpublished( { ids: [ 1 ] }, true ) ).toEqual( {
			ids: [ 1 ],
		} );
	} );
} );

describe( 'the dialog', () => {
	const request = {
		selection: { filter: { edition: 'en', status: 'missing' } },
		editions: [ 'en' ],
		change: '/wp-admin/admin.php?page=sitechorus-translations&edition=en&status=missing',
	};

	function answers( more = {} ) {
		const estimates = [];
		apiFetch.respond( ( call ) => {
			if ( call.path === '/sitechorus/v1/sources' ) {
				return { items: [ AGENT, AI, MANUAL, OTHER ] };
			}
			if ( call.path.startsWith( '/sitechorus/v1/jobs/estimate' ) ) {
				estimates.push( call );
				if ( more.estimate ) {
					return more.estimate( call, estimates.length );
				}
				return call.data.source === 'manual'
					? estimate( {
							id: null,
							paid: false,
							sentence:
								'12 posts, about 9,800 words. Nothing is sent anywhere.',
						} )
					: estimate();
			}
			if ( more.other ) {
				return more.other( call );
			}
			throw new Error( `Unexpected ${ call.path }` );
		} );
		return estimates;
	}

	test( 'lists the sources in order with readiness, preselects and estimates first', async () => {
		const estimates = answers();
		await show( request );

		const cards = Array.from(
			container.querySelectorAll( '.sc-choice b' )
		).map( ( title ) => title.textContent );
		expect( cards ).toEqual( [ 'By hand', 'WordPress AI', 'DeepL' ] );
		expect(
			container.querySelector( 'input[value="deepl"]' ).disabled
		).toBe( true );
		expect( container.textContent ).toContain(
			'Add your key in Translation sources.'
		);
		expect(
			container.querySelector( 'input[value="wordpress-ai"]' ).checked
		).toBe( true );
		expect( container.textContent ).toContain(
			'Everything missing in English: 12 posts.'
		);
		expect(
			container.querySelector( 'a[href*="status=missing"]' ).textContent
		).toContain( 'Change' );
		expect( estimates ).toHaveLength( 1 );
		expect( estimates[ 0 ].path ).toBe( '/sitechorus/v1/jobs/estimate' );
		expect( estimates[ 0 ].data ).toEqual( {
			selection: request.selection,
			editions: [ 'en' ],
			source: 'wordpress-ai',
			status: 'publish',
		} );
		expect(
			container.querySelector( '[data-sitechorus-estimate]' ).textContent
		).toContain( 'Runs with your key' );
		expect( primary().textContent ).toBe( 'Translate 12 posts' );
		expect( primary().disabled ).toBe( false );
		expect( container.textContent ).toContain(
			'Only the texts of these items are sent, with your glossary and translation notes. No text is sent until you click Translate.'
		);
		expect( container.textContent ).toContain(
			'Translations are published right away. English is hidden, so only you see them.'
		);
	} );

	test( 'a single ready source is shown selected', async () => {
		apiFetch.respond( ( call ) => {
			if ( call.path === '/sitechorus/v1/sources' ) {
				return {
					items: [
						MANUAL,
						{ ...AI, ready: false, reason: 'needs_wordpress_7' },
					],
				};
			}
			return estimate( {
				id: null,
				paid: false,
				sentence:
					'12 posts, about 9,800 words. Nothing is sent anywhere.',
			} );
		} );
		await show( request );

		expect(
			container.querySelector( 'input[value="manual"]' ).checked
		).toBe( true );
		expect(
			container.querySelector( 'input[value="wordpress-ai"]' ).disabled
		).toBe( true );
		expect( container.textContent ).toContain( 'Needs WordPress 7.0.' );
		expect( primary().textContent ).toBe( 'Copy 12 posts' );
	} );

	test( 'the last used source and publish choice are preselected', async () => {
		answers();
		await show( request, {
			...CONFIG,
			choices: { source: 'manual', status: { en: 'draft' } },
		} );

		expect(
			container.querySelector( 'input[value="manual"]' ).checked
		).toBe( true );
		expect( primary().textContent ).toBe( 'Copy 12 posts' );
		expect( container.textContent ).toContain(
			'Nothing is sent anywhere.'
		);
		expect( container.textContent ).toContain(
			'Copies are saved as drafts.'
		);
		expect( container.textContent ).not.toContain(
			'Only the texts of these items are sent, with your glossary and translation notes.'
		);
	} );

	test( 'an update offers no choice for new translations', async () => {
		const lines = () =>
			Array.from(
				container.querySelectorAll( '.sc-translate-then > p' )
			).map( ( line ) => line.textContent );
		const change = () =>
			container
				.querySelector( '.sc-translate-then' )
				.textContent.includes( 'what happens with new translations' );
		let items = { total: 2, create: 0, update: 2 };
		answers( { estimate: () => estimate( { items } ) } );

		await show( { ...request, editions: [ 'fr' ] } );
		expect( primary().textContent ).toBe( 'Update 2 posts' );
		expect( lines() ).toEqual( [
			'Updates in French are saved as drafts for you to apply.',
		] );
		expect( change() ).toBe( false );
		act( () => root.unmount() );
		container.remove();

		// One new translation and one update: both are said.
		items = { total: 2, create: 1, update: 1 };
		await show( { ...request, editions: [ 'fr' ] } );
		expect( lines() ).toEqual( [
			'Translations are published right away. French is live.',
			'Updates in French are saved as drafts for you to apply.',
		] );
		expect( change() ).toBe( true );
	} );

	test( 'the estimate refreshes when the source or the choice changes, and after an hour', async () => {
		jest.useFakeTimers();
		const estimates = answers();
		await show( request );
		expect( estimates ).toHaveLength( 1 );

		await click( container.querySelector( 'input[value="manual"]' ) );
		expect( estimates ).toHaveLength( 2 );
		expect( estimates[ 1 ].path ).toBe(
			'/sitechorus/v1/jobs/estimate?dry_run=true'
		);
		expect( estimates[ 1 ].data.source ).toBe( 'manual' );
		expect( estimates[ 1 ].data.status ).toBeUndefined();

		await click( container.querySelector( 'input[value="wordpress-ai"]' ) );
		await click(
			Array.from( container.querySelectorAll( 'button' ) ).find(
				( button ) => button.textContent.startsWith( 'Change' )
			)
		);
		await click( container.querySelector( 'input[value="draft"]' ) );
		expect( estimates[ estimates.length - 1 ].data.status ).toBe( 'draft' );
		expect( container.textContent ).toContain(
			'Translations are saved as drafts.'
		);

		const before = estimates.length;
		await act( async () => {
			jest.advanceTimersByTime( ESTIMATE_LIFETIME_MS );
		} );
		await flush();
		expect( estimates ).toHaveLength( before + 1 );
	} );

	test( 'shows a skeleton and "Estimating…" while the estimate loads', async () => {
		let release;
		answers( {
			estimate: () =>
				new Promise( ( resolve ) => {
					release = () => resolve( estimate() );
				} ),
		} );
		await show( request );

		expect( container.querySelector( '.sc-skeleton' ) ).not.toBeNull();
		expect( primary().textContent ).toBe( 'Estimating…' );
		expect( primary().disabled ).toBe( true );

		await act( async () => release() );
		await flush();
		expect( primary().textContent ).toBe( 'Translate 12 posts' );
	} );

	test( 'the run starts with the estimate it showed, then progress lists each finished item', async () => {
		jest.useFakeTimers();
		const started = [];
		let polls = 0;
		answers( {
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					started.push( call.data );
					return {
						job: {
							id: 'RUN1',
							status: 'queued',
							title: '12 posts into English with WordPress AI',
							progress: { done: 0, total: 12 },
						},
					};
				}
				if ( call.path === '/sitechorus/v1/jobs/RUN1' ) {
					polls++;
					const done = polls === 1 ? 1 : 12;
					return {
						id: 'RUN1',
						status: polls === 1 ? 'running' : 'done',
						title: '12 posts into English with WordPress AI',
						progress: { done, total: 12 },
						items: [
							{
								id: 'I1',
								object: { kind: 'post', id: 41 },
								title: 'Watering tomatoes properly',
								status: 'done',
								translation: 88,
							},
							...( polls === 1
								? []
								: [
										{
											id: 'I2',
											object: { kind: 'post', id: 42 },
											title: 'Sowing beans',
											status: 'failed',
											error: {
												message:
													'A link in 1 part got lost in the translation.',
											},
										},
									] ),
						],
					};
				}
				throw new Error( call.path );
			},
		} );
		const onClose = await show( request );

		await click( primary() );
		expect( started ).toEqual( [
			{
				selection: request.selection,
				editions: [ 'en' ],
				source: 'wordpress-ai',
				status: 'publish',
				confirm_estimate: '01JD5A7K3Q8R2M4N6P8S0T2V4W',
			},
		] );
		expect( container.textContent ).toContain(
			'Translating 12 posts into English. 0 of 12 done.'
		);

		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		await flush();
		const line = container.querySelector( '.sc-translate-lines li' );
		expect( line.textContent ).toContain(
			'Done: Watering tomatoes properly · Open'
		);
		expect( line.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			'/wp-admin/post.php?action=edit&post=88'
		);
		expect( container.textContent ).toContain( '1 of 12 done.' );

		const background = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( button ) => button.textContent === 'Run in the background' );
		expect( background ).toBeDefined();

		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		await flush();
		expect( container.textContent ).toContain(
			'Failed: Sowing beans. A link in 1 part got lost in the translation.'
		);
		expect( container.textContent ).toContain( '12 of 12 done.' );
		expect(
			container.querySelector( 'a[href$="job=RUN1"]' ).textContent
		).toBe( 'Open the run' );
		await click( primary() );
		// The screen behind gets the result, to reload and report it.
		expect( onClose ).toHaveBeenCalledWith(
			null,
			true,
			'12 posts into English with WordPress AI: 12 of 12 done.'
		);
	} );

	test( 'a run that ended before its start was answered lists what it did at once', async () => {
		jest.useFakeTimers();
		const run = {
			id: 'RUN1',
			status: 'done',
			title: '2 posts into English with WordPress AI',
			summary: '1 of 2 done, 1 failed.',
			progress: { done: 2, total: 2, failed: 1 },
		};
		const reads = [];
		answers( {
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					return { job: run };
				}
				reads.push( call.path );
				return {
					...run,
					items: [
						{
							id: 'I1',
							object: { kind: 'post', id: 41 },
							title: 'Watering tomatoes properly',
							status: 'done',
							translation: 88,
						},
						{
							id: 'I2',
							object: { kind: 'post', id: 42 },
							title: 'Sowing beans',
							status: 'failed',
							error: { message: 'The original was deleted.' },
						},
					],
				};
			},
		} );
		await show( request );
		await click( primary() );

		expect(
			Array.from(
				container.querySelectorAll( '.sc-translate-lines li' )
			).map( ( line ) => line.textContent )
		).toEqual( [
			expect.stringContaining( 'Done: Watering tomatoes properly' ),
			expect.stringContaining(
				'Failed: Sowing beans. The original was deleted.'
			),
		] );
		expect( container.textContent ).toContain(
			'2 posts into English with WordPress AI: 1 of 2 done, 1 failed.'
		);
		expect( primary().textContent ).toBe( 'Close' );

		// It is read once, not followed.
		await act( async () => {
			jest.advanceTimersByTime( 2 * POLL_MS );
		} );
		await flush();
		expect( reads ).toEqual( [ '/sitechorus/v1/jobs/RUN1' ] );
	} );

	test( 'a run that ended at once is reported even when its items cannot be read', async () => {
		answers( {
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					return {
						job: {
							id: 'RUN1',
							status: 'done',
							title: '1 post into English with WordPress AI',
							progress: { done: 1, total: 1 },
						},
					};
				}
				throw new Error( 'The server did not answer.' );
			},
		} );
		await show( request );
		await click( primary() );

		expect( container.textContent ).toContain(
			'1 post into English with WordPress AI: 1 of 1 done.'
		);
		expect( container.textContent ).not.toContain(
			'The server did not answer.'
		);
		expect(
			container.querySelector( 'a[href$="job=RUN1"]' ).textContent
		).toBe( 'Open the run' );
	} );

	test( 'a run that pauses while its source is down says why and when it tries again', async () => {
		jest.useFakeTimers();
		const sentence =
			'Paused: WordPress AI cannot translate right now. SiteChorus tries again at 14:20 and goes on by itself when WordPress AI works again. Nothing waiting was charged.';
		let polls = 0;
		answers( {
			other: ( call ) => {
				const run = {
					id: 'RUN1',
					status: 'running',
					title: '12 posts into English with WordPress AI',
					progress: { done: 0, total: 12 },
					paused: null,
					items: [],
				};
				if ( call.path === '/sitechorus/v1/jobs' ) {
					return { job: { ...run, status: 'queued' } };
				}
				polls++;
				return polls === 1
					? {
							...run,
							paused: {
								since: '2026-12-16T13:15:00+00:00',
								next_try_at: '2026-12-16T13:20:00+00:00',
								reason: 'source_unavailable',
								source: 'wordpress-ai',
								sentence,
							},
						}
					: { ...run, progress: { done: 1, total: 12 } };
			},
		} );
		await show( request );
		await click( primary() );

		const paused = () =>
			container.querySelector(
				'[data-sitechorus-progress][aria-live="polite"] [data-sitechorus-paused]'
			);
		expect( paused() ).toBeNull();

		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		await flush();
		expect( paused().textContent ).toBe( sentence );
		expect( container.textContent ).toContain( '0 of 12 done.' );

		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		await flush();
		expect( paused() ).toBeNull();
		expect( container.textContent ).toContain( '1 of 12 done.' );
	} );

	test( 'a finished run with a failed item says so with the problem colour and offers Retry', async () => {
		jest.useFakeTimers();
		answers( {
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					return {
						job: {
							id: 'RUN1',
							status: 'queued',
							title: '2 posts into English with WordPress AI',
							progress: { done: 0, total: 2, failed: 0 },
						},
					};
				}
				if ( call.path === '/sitechorus/v1/jobs/RUN1' ) {
					return {
						id: 'RUN1',
						status: 'done',
						title: '2 posts into English with WordPress AI',
						summary: '1 of 2 done, 1 failed.',
						source: 'wordpress-ai',
						editions: [ 'en' ],
						creation_status: 'publish',
						estimate: { quality: null },
						progress: { done: 2, total: 2, failed: 1 },
						items: [
							{
								id: 'I1',
								object: { kind: 'post', id: 41 },
								title: 'Watering tomatoes properly',
								status: 'done',
								translation: 88,
							},
							{
								id: 'I2',
								object: { kind: 'post', id: 42 },
								title: 'Sowing beans',
								status: 'failed',
								error: {
									message:
										'A link in 1 part got lost in the translation. Saved as a draft because 1 part could not be translated.',
								},
							},
							{
								id: 'I3',
								object: { kind: 'media', id: null },
								title: null,
								status: 'done',
								translation: null,
							},
						],
					};
				}
				throw new Error( call.path );
			},
		} );
		const onRetry = jest.fn();
		await show( request, CONFIG, onRetry );

		await click( primary() );
		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		await flush();

		expect( container.textContent ).toContain(
			'2 posts into English with WordPress AI: 1 of 2 done, 1 failed.'
		);
		expect( container.textContent ).not.toContain( '2 of 2 done' );
		// An item about something the person may not read names and opens nothing.
		expect( container.textContent ).toContain( 'An item you may not see' );
		expect( container.innerHTML ).not.toContain( 'null' );
		// The bar shows what worked and what failed in two tones, never all red.
		const bar = container.querySelector( '[role="progressbar"]' );
		const [ worked, failedShare ] = bar.querySelectorAll( 'i' );
		expect( worked.style.width ).toBe( '50%' );
		expect( failedShare.className ).toBe( 'sc-progress-failed' );
		expect( failedShare.style.width ).toBe( '50%' );
		const failed = container.querySelector( '.sc-translate-failed' );
		expect( failed.textContent ).toContain(
			'Saved as a draft because 1 part could not be translated.'
		);
		const retry = Array.from( failed.querySelectorAll( 'button' ) ).find(
			( button ) => button.textContent.startsWith( 'Retry' )
		);
		expect( retry ).toBeDefined();
		await click( retry );
		expect( onRetry ).toHaveBeenCalledWith( {
			selection: { job_items_failed_of: 'RUN1' },
			editions: [ 'en' ],
			source: 'wordpress-ai',
			options: { status: 'publish', quality: '' },
		} );
	} );

	test( 'unpublished originals a filter left out are named, and "Include" takes them', async () => {
		const estimates = answers( {
			estimate: ( call ) =>
				estimate( {
					unpublished_left_out: call.data.selection.filter
						.include_unpublished
						? 0
						: 1,
				} ),
		} );
		await show( request );

		const line = container.querySelector( '[data-sitechorus-left-out]' );
		expect( line.textContent ).toContain( '1 unpublished item left out.' );
		await click( line.querySelector( 'button' ) );
		await flush();

		expect( estimates ).toHaveLength( 2 );
		expect( estimates[ 1 ].data.selection ).toEqual( {
			filter: {
				edition: 'en',
				status: 'missing',
				include_unpublished: true,
			},
		} );
		expect(
			container.querySelector( '[data-sitechorus-left-out]' )
		).toBeNull();
		expect( container.textContent ).toContain(
			'Unpublished items are included. Their translations stay as unpublished as their originals.'
		);
	} );

	test( 'an adapted version in the selection is named as left to the person', async () => {
		answers( { estimate: () => estimate( { adapted_left_out: 1 } ) } );
		await show( request );

		expect(
			container.querySelector( '[data-sitechorus-adapted]' ).textContent
		).toBe( '1 adapted version is left to you.' );
	} );

	test( 'translations made from another translation are named with the way to update them', async () => {
		const INDIRECT = {
			count: 3,
			groups: [ { edition: 'en', source_edition: 'de', count: 3 } ],
			items: [],
			more: 0,
			sentence:
				'3 English translations were made from German. Update them from their German pages.',
			link: {
				label: 'Review these translations',
				url: '/wp-admin/admin.php?page=sitechorus-translations&edition=en&include=1,2,3',
			},
		};
		const line = () =>
			container.querySelector( '[data-sitechorus-indirect]' );
		let fields = {
			items: { total: 3, create: 0, update: 0, skipped: 3 },
			indirect_left_out: INDIRECT,
		};
		answers( {
			estimate: () => estimate( fields ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					return {
						job: {
							id: 'RUN1',
							status: 'done',
							title: '2 posts into English with WordPress AI',
							progress: { done: 2, total: 2 },
							items: [],
							estimate: estimate( fields ),
						},
					};
				}
				throw new Error( call.path );
			},
		} );

		// The only reason: no general sentence beside it.
		await show( request );
		expect( line().textContent ).toBe(
			INDIRECT.sentence + ' Review these translations'
		);
		expect( line().querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			INDIRECT.link.url
		);
		expect( line().closest( '[aria-live]' ) ).not.toBeNull();
		expect( container.textContent ).not.toContain( 'Nothing to translate' );
		expect(
			container.querySelector( '[data-sitechorus-estimate]' )
		).toBeNull();
		expect( primary().disabled ).toBe( true );
		act( () => root.unmount() );
		container.remove();

		// Two versions of one page: its translation counts once.
		fields = {
			items: { total: 4, create: 0, update: 0, skipped: 4 },
			indirect_left_out: { ...INDIRECT, selected: 4 },
		};
		await show( request );
		expect( line().textContent ).toContain( INDIRECT.sentence );
		expect( container.textContent ).not.toContain( 'Nothing to translate' );
		act( () => root.unmount() );
		container.remove();

		// Beside others with nothing to do, and with nothing the person may open.
		fields = {
			items: { total: 5, create: 0, update: 0, skipped: 5 },
			indirect_left_out: { ...INDIRECT, link: null },
		};
		await show( request );
		expect( line().textContent ).toBe( INDIRECT.sentence );
		expect( line().querySelector( 'a' ) ).toBeNull();
		expect( container.textContent ).toContain(
			'Nothing to translate: every other item is up to date or waits for you.'
		);
		act( () => root.unmount() );
		container.remove();

		// Beside work, before the run and in its result.
		fields = {
			posts: 5,
			items: { total: 5, create: 2, update: 0, skipped: 3 },
			indirect_left_out: INDIRECT,
		};
		await show( request );
		expect( line().textContent ).toContain( INDIRECT.sentence );
		expect( container.textContent ).not.toContain( 'Nothing to translate' );
		await click( primary() );
		expect( container.textContent ).toContain( 'Open the run' );
		expect( line().textContent ).toContain( INDIRECT.sentence );
		act( () => root.unmount() );
		container.remove();

		fields = { indirect_left_out: null };
		await show( request );
		expect( line() ).toBeNull();
	} );

	test( 'one part that needs a decision is taken with a one-part run', async () => {
		const calls = [];
		apiFetch.respond( ( call ) => {
			if ( call.path === '/sitechorus/v1/sources' ) {
				return { items: [ MANUAL, AI ] };
			}
			if (
				call.path.startsWith(
					'/sitechorus/v1/content/post/41/conflicts'
				)
			) {
				calls.push( call );
				if ( call.path.endsWith( '?dry_run=true' ) ) {
					return {
						dry_run: true,
						job: null,
						estimate: estimate( {
							posts: 1,
							items: { total: 1, create: 0, update: 1 },
							sentence: '1 post, about 12 words.',
						} ),
					};
				}
				return {
					job: {
						id: 'TAKE1',
						status: 'queued',
						title: '1 post into English with WordPress AI',
						progress: { done: 0, total: 1 },
					},
				};
			}
			throw new Error( `Unexpected ${ call.path }` );
		} );
		await show( {
			selection: {
				take: {
					kind: 'post',
					id: 41,
					edition: 'en',
					key: 'blocks/3/p',
				},
			},
			editions: [ 'en' ],
			title: 'Tomaten richtig gießen',
			source: 'wordpress-ai',
		} );

		expect(
			Array.from( container.querySelectorAll( '.sc-choice b' ) ).map(
				( title ) => title.textContent
			)
		).toEqual( [ 'WordPress AI' ] );
		expect( container.textContent ).toContain(
			'One part of "Tomaten richtig gießen" into English.'
		);
		expect( container.textContent ).toContain(
			'The new translation replaces your text in this part.'
		);
		expect( calls[ 0 ] ).toEqual( {
			path: '/sitechorus/v1/content/post/41/conflicts?dry_run=true',
			method: 'POST',
			data: {
				edition: 'en',
				key: 'blocks/3/p',
				resolution: 'take',
				source: 'wordpress-ai',
			},
		} );
		expect( primary().textContent ).toBe( 'Translate this part' );

		await click( primary() );
		expect( calls[ 1 ] ).toEqual( {
			path: '/sitechorus/v1/content/post/41/conflicts',
			method: 'POST',
			data: {
				edition: 'en',
				key: 'blocks/3/p',
				resolution: 'take',
				source: 'wordpress-ai',
				confirm_estimate: '01JD5A7K3Q8R2M4N6P8S0T2V4W',
			},
		} );
		expect( container.textContent ).toContain( '0 of 1 done.' );
	} );

	test( 'the focus starts on the chosen source', async () => {
		answers();
		await show( request );

		expect( document.activeElement ).toBe(
			container.querySelector( 'input[value="wordpress-ai"]' )
		);
	} );

	test( '"Run in the background" stays available while the run starts', async () => {
		let started;
		answers( {
			other: () =>
				new Promise( ( resolve ) => {
					started = resolve;
				} ),
		} );
		const onClose = await show( request );
		await click( primary() );

		expect( container.textContent ).toContain( 'Starting the run…' );
		const background = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( button ) => button.textContent === 'Run in the background' );
		expect( background.disabled ).toBe( false );
		await click( background );
		expect( onClose ).not.toHaveBeenCalled();

		// The dialog closes with the run as soon as the start answers.
		await act( async () => {
			started( {
				job: {
					id: 'RUN3',
					status: 'queued',
					title: 'Run',
					progress: { done: 0, total: 12 },
				},
			} );
		} );
		await flush();
		expect( onClose ).toHaveBeenCalledWith(
			expect.objectContaining( { id: 'RUN3' } ),
			true
		);
	} );

	test( '"Run in the background" hands the run back to the screen', async () => {
		answers( {
			other: () => ( {
				job: {
					id: 'RUN2',
					status: 'queued',
					title: 'Run',
					progress: { done: 0, total: 12 },
				},
			} ),
		} );
		const onClose = await show( request );
		await click( primary() );
		await click(
			Array.from( container.querySelectorAll( 'button' ) ).find(
				( button ) => button.textContent === 'Run in the background'
			)
		);
		expect( onClose ).toHaveBeenCalledWith(
			expect.objectContaining( { id: 'RUN2' } ),
			true,
			''
		);
	} );

	test( 'a retry preselects the source of the run it retries', async () => {
		answers();
		await show(
			{
				selection: { job_items_failed_of: 'RUN1' },
				editions: [ 'en' ],
				source: 'manual',
			},
			{ ...CONFIG, choices: { source: 'wordpress-ai', status: {} } }
		);

		expect(
			container.querySelector( 'input[value="manual"]' ).checked
		).toBe( true );
		expect( container.textContent ).toContain(
			'Copies the originals into English as drafts.'
		);
	} );

	test( 'closing the dialog stops the copies that have not started', async () => {
		const copies = [];
		let release;
		answers( {
			other: ( call ) => {
				copies.push( call );
				return new Promise( ( resolve ) => {
					release = () => resolve( { post_id: 90 } );
				} );
			},
		} );
		const onClose = await show(
			{
				selection: {
					objects: [
						{ kind: 'post', id: 1 },
						{ kind: 'post', id: 2 },
						{ kind: 'post', id: 3 },
					],
				},
				editions: [ 'en' ],
			},
			{ ...CONFIG, choices: { source: 'manual', status: {} } }
		);
		await click( primary() );
		expect( copies ).toHaveLength( 1 );

		// Escape closes; the copy on its way finishes, the others never start.
		await act( async () => {
			container.querySelector( '[role="dialog"]' ).dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: 'Escape',
					bubbles: true,
				} )
			);
		} );
		expect( onClose ).toHaveBeenCalledWith( null, false, '' );
		act( () => root.unmount() );
		root = null;
		await act( async () => release() );
		await flush();
		expect( copies ).toHaveLength( 1 );
	} );

	test( 'By hand updates what needs no new text in a run', async () => {
		const calls = [];
		answers( {
			estimate: () =>
				estimate( {
					id: null,
					paid: false,
					posts: 1,
					items: { total: 1, create: 0, update: 1 },
				} ),
			other: ( call ) => {
				calls.push( call );
				return {
					job: {
						id: 'RUN1',
						status: 'done',
						title: 'Update of "Contact" in English',
						progress: { done: 1, total: 1 },
					},
				};
			},
		} );
		await show(
			{ selection: { ids: [ 1 ] }, editions: [ 'en' ] },
			{ ...CONFIG, choices: { source: 'manual', status: {} } }
		);
		expect( primary().textContent ).toBe( 'Update 1 post' );
		await click( primary() );
		expect( calls[ 0 ] ).toMatchObject( {
			path: '/sitechorus/v1/jobs',
			method: 'POST',
			data: { source: 'manual', selection: { ids: [ 1 ] } },
		} );
	} );

	test( 'By hand copies a small selection itself, one line per item', async () => {
		const copies = [];
		answers( {
			other: ( call ) => {
				if ( call.path.startsWith( '/sitechorus/v1/content?' ) ) {
					return {
						items: [
							{
								kind: 'post',
								id: 41,
								role: 'original',
								title: 'Watering tomatoes',
							},
							{
								kind: 'post',
								id: 42,
								role: null,
								title: 'Sowing beans',
							},
						],
					};
				}
				if ( call.path.endsWith( '/translations' ) ) {
					copies.push( call );
					if ( call.path.includes( '/42/' ) ) {
						throw apiError(
							'sitechorus_edition_taken',
							'Already in English.'
						);
					}
					return { post_id: 90 };
				}
				throw new Error( call.path );
			},
		} );
		const onClose = await show( request, {
			...CONFIG,
			choices: { source: 'manual', status: {} },
		} );
		await click( primary() );

		expect( copies.map( ( call ) => call.data ) ).toEqual( [
			{ edition: 'en', method: 'copy' },
			{ edition: 'en', method: 'copy' },
		] );
		expect(
			apiFetch.mock.calls.some(
				( [ call ] ) => call.path === '/sitechorus/v1/jobs'
			)
		).toBe( false );
		expect( container.textContent ).toContain(
			'Done: Watering tomatoes · Open'
		);
		expect(
			container.querySelector( '[data-sitechorus-result]' ).textContent
		).toBe(
			'Copied 1 item into English as a draft. 1 already had a version and was left as it is. Open Translations'
		);

		// Closing tells the screen that something changed, with the result for its notice.
		await click( primary() );
		expect( onClose ).toHaveBeenCalledWith(
			null,
			true,
			'Copied 1 item into English as a draft. 1 already had a version and was left as it is.'
		);
	} );

	test( 'a changed estimate replaces the one on screen and the button follows it', async () => {
		answers( {
			other: () => {
				throw apiError(
					'sitechorus_estimate_changed',
					'The content changed since the estimate, so nothing was started.',
					{
						details: {
							new_estimate: estimate( {
								id: 'NEW',
								posts: 13,
								items: { total: 13, create: 13, update: 0 },
							} ),
						},
					}
				);
			},
		} );
		await show( request );
		await click( primary() );

		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toContain(
			'The content changed since the estimate, so nothing was started.'
		);
		expect( primary().textContent ).toBe( 'Translate 13 posts' );
		expect( primary().disabled ).toBe( false );
	} );

	test( 'a source that stopped working offers "Try again" and starts nothing', async () => {
		answers( {
			estimate: ( call, count ) => {
				if ( count === 1 ) {
					throw apiError(
						'sitechorus_source_failed',
						'WordPress AI did not answer.'
					);
				}
				if ( count === 2 ) {
					throw apiError(
						'sitechorus_source_unavailable',
						'WordPress AI is not ready, so nothing was started.',
						{ details: { reason: 'no_ai_provider' } }
					);
				}
				return estimate();
			},
		} );
		await show( request );
		const tryAgain = () =>
			Array.from(
				container.querySelectorAll( '[data-sitechorus-problem] button' )
			).find( ( button ) => button.textContent === 'Try again' );

		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toContain( 'WordPress AI did not answer.' );
		expect( primary().disabled ).toBe( true );

		// "Try again" is the person's own: a refusal as not ready now shows too.
		await click( tryAgain() );
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toContain( 'WordPress AI is not ready, so nothing was started.' );
		expect(
			container.querySelector( 'input[value="wordpress-ai"]' ).checked
		).toBe( true );

		await click( tryAgain() );
		expect(
			container.querySelector( '[data-sitechorus-problem]' )
		).toBeNull();
		expect( primary().disabled ).toBe( false );
	} );

	test( 'an estimate the dialog asked for by itself that finds the source not ready moves on without a problem', async () => {
		const estimates = answers( {
			estimate: ( call ) => {
				if ( call.data.source === 'wordpress-ai' ) {
					throw apiError(
						'sitechorus_source_unavailable',
						'WordPress AI is not ready, so nothing was started.',
						{
							details: {
								source: 'wordpress-ai',
								reason: 'no_ai_provider',
							},
							next_step: {
								text: "Connect an AI provider that writes text in WordPress's AI settings, then test the source again.",
							},
						}
					);
				}
				return estimate( {
					id: null,
					paid: false,
					sentence:
						'12 posts, about 9,800 words. Nothing is sent anywhere.',
				} );
			},
		} );
		await show( request );

		expect( estimates.map( ( call ) => call.data.source ) ).toEqual( [
			'wordpress-ai',
			'manual',
		] );
		const ai = container.querySelector( 'input[value="wordpress-ai"]' );
		expect( ai.disabled ).toBe( true );
		expect( ai.checked ).toBe( false );
		const card = ai.closest( '.sc-choice' );
		expect( card.className ).toContain( 'sc-choice--off' );
		expect( card.textContent ).toContain(
			"Connect an AI provider that writes text in WordPress's AI settings, then test the source again. Open WordPress AI settings"
		);
		expect( card.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			CONFIG.urls.aiSettings
		);
		const manual = container.querySelector( 'input[value="manual"]' );
		expect( manual.checked ).toBe( true );
		expect( document.activeElement ).toBe( manual );
		expect(
			container.querySelector( '[data-sitechorus-problem]' )
		).toBeNull();
		expect( container.textContent ).not.toContain( 'nothing was started' );
		expect( primary().textContent ).toBe( 'Copy 12 posts' );
		expect( primary().disabled ).toBe( false );
	} );

	test( 'a refusal of a source the person chose shows as before', async () => {
		answers( {
			estimate: ( call ) => {
				if ( call.data.source === 'wordpress-ai' ) {
					throw apiError(
						'sitechorus_source_unavailable',
						'WordPress AI is not ready, so nothing was started.',
						{ details: { reason: 'no_ai_provider' } }
					);
				}
				return estimate( {
					id: null,
					paid: false,
					sentence:
						'12 posts, about 9,800 words. Nothing is sent anywhere.',
				} );
			},
		} );
		await show( request, {
			...CONFIG,
			choices: { source: 'manual', status: {} },
		} );
		expect(
			container.querySelector( 'input[value="manual"]' ).checked
		).toBe( true );

		await click( container.querySelector( 'input[value="wordpress-ai"]' ) );
		const problem = container.querySelector( '[data-sitechorus-problem]' );
		expect( problem.textContent ).toContain(
			'WordPress AI is not ready, so nothing was started.'
		);
		expect(
			Array.from( problem.querySelectorAll( 'button' ) ).map(
				( button ) => button.textContent
			)
		).toEqual( [ 'Try again' ] );
		const ai = container.querySelector( 'input[value="wordpress-ai"]' );
		expect( ai.checked ).toBe( true );
		expect( ai.disabled ).toBe( false );
		expect( primary().disabled ).toBe( true );
	} );

	test( 'a reached cap and missing credits keep the button disabled with their next step', async () => {
		answers( {
			other: () => {
				throw apiError(
					'sitechorus_spending_cap_reached',
					'This run would pass your monthly cap of 50,000 words.'
				);
			},
		} );
		await show( request );
		await click( primary() );
		expect(
			container.querySelector( '[data-sitechorus-problem] a' ).textContent
		).toBe( 'Change the cap' );
		expect( primary().disabled ).toBe( true );

		act( () => root.unmount() );
		root = null;
		container.remove();

		answers( {
			estimate: () =>
				estimate( {
					cost: 4,
					unit: 'credits',
					available: 1,
					purchase_url: 'https://unspar.example/buy',
				} ),
		} );
		await show( request );
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toContain( 'You need 3 more credits for this run.' );
		expect( primary().disabled ).toBe( true );
	} );

	test( 'an unsupported language shows the sentence and its next step', async () => {
		answers( {
			estimate: () => {
				throw apiError(
					'sitechorus_language_unsupported',
					'UnSpar does not translate into Finnish yet.',
					{
						next_step: { text: 'Choose another source.' },
					}
				);
			},
		} );
		await show( request );
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toBe(
			'UnSpar does not translate into Finnish yet. Choose another source.'
		);
	} );
} );
