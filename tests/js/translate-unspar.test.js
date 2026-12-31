/**
 * UnSpar in the Translate dialog: its card in each state, languages it
 * does not translate into, its estimate line and quality, a changed price,
 * the free first run, buying in a second tab, connecting from the dialog
 * and reopening it afterwards.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	TranslateDialog,
	POLL_MS,
	PURCHASE_WAIT_MS,
} from '../../assets/src/translate/dialog';
import {
	badRequestProblem,
	balanceCovers,
	cancelledProblem,
	connectReturn,
	connectedLine,
	creditsNeeded,
	creditsProblem,
	freeRunLabels,
	orderSources,
	preselect,
	priceChangeProblem,
	problemFrom,
	purchaseCallout,
	outsideFreeStart,
	qualityOf,
	resumeOptions,
	resumeRequest,
	sourceHelp,
	sourceLink,
	unsparCard,
	unsparEstimate,
	unsparHelp,
	withLanguages,
} from '../../assets/src/translate/logic';

// The entry point starts itself on load; these tests render the component.
window.sitechorusTranslateStarted = true;
global.IS_REACT_ACT_ENVIRONMENT = true;

const LANGUAGES = [ 'en', 'de', 'es', 'fr', 'it', 'nl', 'pt', 'pl' ];

const MANUAL = {
	id: 'manual',
	label: 'By hand',
	ready: true,
	paid: false,
	runnable: true,
};

// WordPress AI on WordPress 7.0 with AI on, before its first check.
const AI = {
	id: 'wordpress-ai',
	label: 'WordPress AI',
	ready: null,
	reason: 'not_checked',
	next_step:
		'Test the source, or ask for an estimate, to check that WordPress has an AI provider for text.',
	paid: true,
	runnable: true,
};

/**
 * UnSpar as `GET /sources` lists it.
 *
 * @param {Object} more Fields to change.
 * @return {Object} Source.
 */
function unspar( more = {} ) {
	return {
		id: 'unspar',
		label: 'UnSpar',
		ready: true,
		reason: null,
		next_step: null,
		paid: true,
		runnable: true,
		capabilities: {
			languages: LANGUAGES,
			paid: true,
			unit: 'credits',
			strings: true,
		},
		team: 'Birkenhof',
		credits: 25,
		allowance_words: null,
		quality: 'economy',
		...more,
	};
}

const CONFIG = {
	editions: {
		en: { name: 'English', language: 'en-GB', live: true, rule: 'publish' },
		fi: { name: 'Finnish', language: 'fi', live: false, rule: 'publish' },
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
		settings: '/wp-admin/admin.php?page=sitechorus-settings',
		aiSettings: '',
		editPost: '/wp-admin/post.php?action=edit&post=',
		editTerm: '/wp-admin/term.php',
	},
};

/**
 * An UnSpar estimate as `POST /jobs/estimate` answers.
 *
 * @param {Object} more Fields to change.
 * @return {Object} Estimate.
 */
function estimate( more = {} ) {
	return {
		id: 'EST1',
		words: 9800,
		segments: 310,
		cost: 4,
		unit: 'credits',
		paid: true,
		kept: 0,
		posts: 12,
		terms: 0,
		strings: 0,
		items: { total: 12, create: 12, update: 0 },
		sentence:
			'12 pages, 9,800 words. 1,900 words were translated before and are free. 4 credits of your 25. Economy quality (one pass).',
		available: 25,
		free_words: 0,
		memory_words: 1900,
		credits_missing: 0,
		purchase_url: null,
		quality: 'economy',
		free_run: null,
		price_change: null,
		...more,
	};
}

/**
 * A free first run offered with an estimate.
 *
 * @return {Object} Estimate fields.
 */
function freeStart() {
	return {
		cost: 3,
		available: 0,
		free_words: 5000,
		memory_words: 0,
		credits_missing: 3,
		purchase_url: 'https://app.unspar.com/billing/buy?credits=3',
		free_run: {
			items: 6,
			words: 5000,
			total: 12,
			selection: {
				objects: [ 1, 2, 3, 4, 5, 6 ].map( ( id ) => ( {
					kind: 'post',
					id,
				} ) ),
			},
			sentence:
				'9,800 words. Your free start covers 5,000 words, enough for the 6 newest pages. The other 6 pages need 3 credits.',
			estimate: estimate( {
				id: 'FREE1',
				cost: 0,
				posts: 6,
				post_types: { page: 6 },
				items: { total: 6, create: 6, update: 0 },
			} ),
		},
	};
}

const strip = ( text ) => text.replace( /<\/?strong>/g, '' );

/**
 * A browser whose own language is German: numbers formatted without a
 * locale come out as "801.021".
 */
function germanBrowser() {
	const NumberFormat = Intl.NumberFormat;
	jest.spyOn( Intl, 'NumberFormat' ).mockImplementation(
		( locales, options ) => new NumberFormat( locales || 'de-DE', options )
	);
	jest.spyOn( Number.prototype, 'toLocaleString' ).mockImplementation(
		function ( locales, options ) {
			return new NumberFormat( locales || 'de-DE', options ).format(
				this
			);
		}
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

async function show( request, config = CONFIG ) {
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
			/>
		);
	} );
	await flush();
	return onClose;
}

function primary() {
	return container.querySelector( 'button.is-primary' );
}

function button( label ) {
	return Array.from( container.querySelectorAll( 'button' ) ).find(
		( element ) => element.textContent === label
	);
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
	jest.restoreAllMocks();
	document.documentElement.removeAttribute( 'lang' );
} );

describe( 'the rules', () => {
	test( 'the card names the team and credits, or offers to connect', () => {
		expect( sourceHelp( unspar(), 'English' ) ).toBe(
			'Paid service by UnSpar, free to start. A review pass with Standard. Translates and keeps translations up to date, with your glossary and translation memory.'
		);
		// Not connected yet, the free start is the offer.
		expect(
			sourceHelp(
				unspar( { ready: false, reason: 'not_connected' } ),
				'English'
			)
		).toBe(
			'Paid service by UnSpar, free to start. A review pass with Standard. Translates and keeps translations up to date, with your glossary and translation memory.'
		);
		expect( unsparCard( unspar(), true ) ).toEqual( {
			lines: [ 'Connected to UnSpar (Birkenhof) · 25 credits' ],
			connect: false,
		} );
		expect(
			connectedLine(
				unspar( {
					credits: 0,
					allowance_words: { left: 5000, total: 5000 },
				} )
			)
		).toBe(
			'Connected to UnSpar (Birkenhof) · 0 credits · 5,000 free words left'
		);
		expect( connectedLine( unspar( { credits: null } ) ) ).toBe(
			'Connected to UnSpar (Birkenhof)'
		);
		expect(
			connectedLine(
				unspar( {
					credits: 1,
					allowance_words: { left: 5000, total: 5000 },
				} )
			)
		).toBe( 'Connected to UnSpar (Birkenhof) · 1 credit' );
		// Once UnSpar estimated the run, the card shows the estimate's balance, never another one.
		expect(
			unsparCard( unspar(), true, { cost: 1, available: 0, words: 812 } )
				.lines
		).toEqual( [ 'Connected to UnSpar (Birkenhof) · 0 credits' ] );
		expect(
			unsparEstimate( {
				words: 790,
				source_words: 812,
				cost: 1,
				available: 0,
				quality: 'economy',
			} ).marked
		).toBe(
			'UnSpar counts 812 words. This run needs <strong>1 credit</strong>. You have none. Economy quality (one pass).'
		);
		// Texts UnSpar sent for an earlier run end the line, in the server's words.
		expect(
			unsparEstimate( {
				words: 0,
				source_words: 0,
				cost: 0,
				available: 25,
				quality: 'economy',
				reused: {
					parts: 186,
					words: 2400,
					since: '2026-11-23',
					sentence:
						'186 parts use texts UnSpar sent on 23 November for an earlier run. They cost nothing.',
				},
			} ).marked
		).toBe(
			'UnSpar counts 0 words: <strong>0 credits</strong> of your 25. Economy quality (one pass). 186 parts use texts UnSpar sent on 23 November for an earlier run. They cost nothing.'
		);

		const off = unspar( { ready: false, reason: 'not_connected' } );
		expect( unsparCard( off, true ) ).toEqual( {
			lines: [],
			connect: true,
		} );
		expect( unsparCard( off, false ) ).toEqual( {
			lines: [ 'Ask someone who manages SiteChorus to connect UnSpar.' ],
			connect: false,
		} );
		expect(
			unsparCard( { ...off, reason: 'connection_ended' }, true ).lines
		).toEqual( [ 'The UnSpar connection ended.' ] );
		expect(
			unsparCard( { ...off, reason: 'other_site' }, true ).lines
		).toEqual( [
			'This UnSpar connection was made for another site address.',
		] );
		// The card connects itself; no "Set up" link to Settings.
		expect( sourceLink( off, CONFIG.urls ) ).toBeNull();
	} );

	test( 'a team name never stands next to the word "team"', () => {
		document.documentElement.lang = 'en-US';
		const team = unspar( { team: "Vincent's Team", credits: 801021 } );
		expect( connectedLine( team ) ).toBe(
			"Connected to UnSpar (Vincent's Team) · 801,021 credits"
		);
		expect( connectedLine( { ...team, credits: null } ) ).toBe(
			"Connected to UnSpar (Vincent's Team)"
		);
		expect( unsparCard( team, true ).lines ).toEqual( [
			"Connected to UnSpar (Vincent's Team) · 801,021 credits",
		] );
	} );

	test( 'a source known to be ready is preselected before one not checked yet', () => {
		const sources = orderSources( [ MANUAL, AI, unspar() ] );
		expect( sources.map( ( source ) => source.id ) ).toEqual( [
			'manual',
			'wordpress-ai',
			'unspar',
		] );
		expect( preselect( sources, '' ) ).toBe( 'unspar' );
		// Without a ready source that translates, the one not checked yet.
		expect( preselect( orderSources( [ MANUAL, AI ] ), '' ) ).toBe(
			'wordpress-ai'
		);
		const unconnected = orderSources( [
			MANUAL,
			AI,
			unspar( { ready: false, reason: 'not_connected' } ),
		] );
		expect( preselect( unconnected, '' ) ).toBe( 'wordpress-ai' );
		// The source asked for and the last one used come first, when they can run.
		expect( preselect( sources, 'wordpress-ai' ) ).toBe( 'wordpress-ai' );
		expect( preselect( sources, 'manual' ) ).toBe( 'manual' );
		expect( preselect( sources, 'unspar', 'wordpress-ai' ) ).toBe(
			'wordpress-ai'
		);
		expect( preselect( unconnected, 'unspar' ) ).toBe( 'wordpress-ai' );
		expect( preselect( unconnected, 'manual', 'unspar' ) ).toBe( 'manual' );
		// Nothing that translates can run: By hand.
		expect(
			preselect(
				orderSources( [
					MANUAL,
					{ ...AI, ready: false, reason: 'no_ai_provider' },
					unspar( { ready: false, reason: 'not_connected' } ),
				] ),
				''
			)
		).toBe( 'manual' );
	} );

	test( 'a language UnSpar does not translate into greys its card with the sentence', () => {
		const editions = [ { id: 'fi', name: 'Finnish', language: 'fi' } ];
		const [ manual, greyed ] = orderSources(
			withLanguages( [ unspar(), MANUAL ], editions )
		);
		expect( manual.id ).toBe( 'manual' );
		expect( greyed.ready ).toBe( false );
		expect( greyed.reason ).toBe( 'unsupported_language' );
		expect( unsparCard( greyed, true ) ).toEqual( {
			lines: [
				'UnSpar does not translate into Finnish yet. It translates into English, German, Spanish, French, Italian, Dutch, Portuguese and Polish.',
			],
			connect: false,
		} );
		expect( preselect( [ manual, greyed ], 'unspar', 'unspar' ) ).toBe(
			'manual'
		);

		// Any region of a base language it translates into is fine.
		const [ fine ] = withLanguages(
			[ unspar() ],
			[ { id: 'pt', name: 'Portuguese (Brazil)', language: 'pt-BR' } ]
		);
		expect( fine.ready ).toBe( true );

		// Not connected stays not connected, so it can be connected first.
		const [ unconnected ] = withLanguages(
			[ unspar( { ready: false, reason: 'not_connected' } ) ],
			editions
		);
		expect( unconnected.reason ).toBe( 'not_connected' );
	} );

	test( 'the estimate line follows ux.md for economy and standard', () => {
		const economy = unsparEstimate( estimate() );
		expect( economy.plain ).toBe( '' );
		expect( economy.marked ).toBe(
			'UnSpar counts 9,800 words: <strong>4 credits</strong> of your 25. 1,900 words were translated before and are free. Economy quality (one pass).'
		);
		const standard = unsparEstimate(
			estimate( { cost: 8, quality: 'standard' } )
		);
		expect( strip( standard.marked ) ).toBe(
			'UnSpar counts 9,800 words: 8 credits of your 25. 1,900 words were translated before and are free. Standard quality (with a review pass).'
		);
		expect(
			strip(
				unsparEstimate(
					estimate( { memory_words: 0, cost: 1, available: null } )
				).marked
			)
		).toBe(
			'UnSpar counts 9,800 words: 1 credit. Economy quality (one pass).'
		);

		const free = unsparEstimate( estimate( freeStart() ) );
		expect( free.plain ).toBe(
			'9,800 words. Your free start covers 5,000 words, enough for the 6 newest pages. The other 6 pages need 3 credits.'
		);
		expect( free.marked ).toBe( 'Economy quality (one pass).' );

		expect( qualityOf( '', unspar( { quality: 'standard' } ) ) ).toBe(
			'standard'
		);
		expect(
			qualityOf( 'economy', unspar( { quality: 'standard' } ) )
		).toBe( 'economy' );
		expect( qualityOf( '', null ) ).toBe( 'economy' );
	} );

	test( 'a free start UnSpar holds for its check is named, and never offered as free', () => {
		const held = unspar( {
			credits: 0,
			allowance_words: { left: 0, total: 0 },
			allowance_state: 'under_review',
		} );
		expect( unsparHelp( held ) ).toBe(
			'Paid service by UnSpar. A review pass with Standard. Translates and keeps translations up to date, with your glossary and translation memory.'
		);
		expect( unsparHelp( held ) ).not.toContain( 'free to start' );
		expect( unsparCard( held, true ).lines ).toEqual( [
			'Connected to UnSpar (Birkenhof) · 0 credits',
			"Your free start is being checked. UnSpar checks some new sign-ups before it grants the free words; until then, buy credits to translate now, or ask UnSpar's support to finish the check.",
		] );
		// An UnSpar that does not report the state reads as before.
		expect( unsparCard( unspar(), true ).lines ).toEqual( [
			'Connected to UnSpar (Birkenhof) · 25 credits',
		] );
		expect(
			unsparHelp( unspar( { allowance_state: 'granted' } ) )
		).toContain( 'free to start' );
	} );

	test( 'a Standard run with free words left says in its estimate why it needs credits', () => {
		const free = unspar( {
			credits: 0,
			allowance_words: { left: 3000, total: 5000 },
		} );
		const standard = estimate( {
			source_words: 54,
			memory_words: 0,
			cost: 1,
			available: 0,
			credits_missing: 1,
			quality: 'standard',
		} );
		expect( strip( unsparEstimate( standard, free ).marked ) ).toBe(
			'UnSpar counts 54 words. Standard is not part of the free start, so this run needs 1 credit. You have none. Standard quality (with a review pass).'
		);
		expect( unsparEstimate( standard, free ).marked ).toContain(
			'needs <strong>1 credit</strong>.'
		);
		// With credits on the team, it says how many there are.
		expect(
			strip(
				unsparEstimate(
					{ ...standard, available: 25, credits_missing: 0 },
					free
				).marked
			)
		).toBe(
			'UnSpar counts 54 words. Standard is not part of the free start, so this run needs 1 credit. You have 25 credits. Standard quality (with a review pass).'
		);
		// Economy uses the free words, and without free words left there is nothing to explain.
		expect(
			strip(
				unsparEstimate(
					{
						...standard,
						quality: 'economy',
						free_words: 54,
						cost: 0,
					},
					free
				).marked
			)
		).toBe(
			'UnSpar counts 54 words: 0 credits of your 0. Your free start covers 54 words. Economy quality (one pass).'
		);
		expect( strip( unsparEstimate( standard, unspar() ).marked ) ).toBe(
			'UnSpar counts 54 words. This run needs 1 credit. You have none. Standard quality (with a review pass).'
		);
		expect( outsideFreeStart( standard, free ) ).toBe( true );
		expect( outsideFreeStart( standard, null ) ).toBe( false );
	} );

	test( 'with no credits the estimate says what the run needs, and the problem keeps only its action', () => {
		const none = estimate( {
			source_words: 54,
			memory_words: 0,
			cost: 1,
			available: 0,
			credits_missing: 1,
			purchase_url: 'https://unspar.test/buy',
		} );
		expect( strip( unsparEstimate( none, unspar() ).marked ) ).toBe(
			'UnSpar counts 54 words. This run needs 1 credit. You have none. Economy quality (one pass).'
		);
		expect( unsparEstimate( none, unspar() ).marked ).not.toContain(
			'of your 0'
		);
		const problem = creditsProblem( none );
		expect( problem.message ).toBe( '' );
		expect( problem.blocks ).toBe( true );
		expect( problem.link ).toEqual( {
			url: 'https://unspar.test/buy',
			label: 'Buy credits',
			buy: true,
		} );
		// Some credits, too few: the estimate says "of your 2", the problem what is missing.
		const few = { ...none, cost: 4, available: 2, credits_missing: 2 };
		expect( strip( unsparEstimate( few, unspar() ).marked ) ).toBe(
			'UnSpar counts 54 words: 4 credits of your 2. Economy quality (one pass).'
		);
		expect( creditsProblem( few ).message ).toBe(
			'You need 2 more credits for this run.'
		);
	} );

	test( 'a free start for one of two posts names them, and buys both', () => {
		const labels = freeRunLabels(
			estimate( {
				credits_missing: 1,
				purchase_url: 'https://unspar.test/buy',
				free_run: {
					items: 1,
					total: 2,
					sentence:
						'54 words. Your free start covers the newest post (27 words). The other post needs 1 credit.',
					estimate: {
						id: 'est_free',
						posts: 1,
						post_types: { post: 1 },
					},
				},
			} )
		);
		expect( labels ).toEqual( {
			primary: 'Translate 1 post for free',
			secondary: 'Buy 1 credit and translate both',
		} );
	} );

	test( 'every refused request (400) is a plain sentence, never the validation text', () => {
		const raw = {
			code: 'sitechorus_invalid_parameter',
			message:
				'The request body is not valid: source_options is not a valid property of Object. Fix the parameters named in details and send the request again.',
			data: { status: 400, details: { params: { source_options: 'x' } } },
		};
		const problem = problemFrom( raw, CONFIG.urls, true );
		expect( problem.message ).toBe(
			'SiteChorus could not start this. Reload the page and try again.'
		);
		expect( problem.code ).toBe( 'sitechorus_invalid_parameter' );
		expect( problem.message ).not.toContain( 'source_options' );
		expect(
			problemFrom(
				{
					code: 'rest_invalid_param',
					message: 'Invalid parameter(s): edition',
					data: { status: 400 },
				},
				CONFIG.urls,
				false
			).code
		).toBe( 'rest_invalid_param' );
		expect(
			badRequestProblem( 'sitechorus_selection_too_large' ).message
		).toBe(
			'This is more than one run can take. Choose fewer items, then try again.'
		);
		expect(
			badRequestProblem( 'sitechorus_selection_too_large' ).code
		).toBeUndefined();
		expect( badRequestProblem( '' ).code ).toBe( 'http_400' );
	} );

	test( 'a site the one-click connection cannot reach warns and links to the key field', () => {
		const mismatch = {
			code: 'sitechorus_unspar_address_mismatch',
			message:
				'The one-click connection needs the site and its admin on one address. This site is at www.example.com, but its admin is at admin.example.com. Paste a team API key instead.',
			data: {
				status: 409,
				details: {
					site: 'www.example.com',
					admin: 'admin.example.com',
				},
				next_step: {
					text: 'Send a team API key as api_key instead.',
					api: { method: 'PATCH', path: '/sources/unspar' },
				},
			},
		};
		const https = {
			code: 'sitechorus_unspar_https_required',
			message:
				'The one-click connection needs HTTPS. Paste a team API key instead.',
			data: {
				status: 409,
				details: {},
				next_step: {
					text: 'Send a team API key as api_key instead.',
					api: { method: 'PATCH', path: '/sources/unspar' },
				},
			},
		};

		for ( const error of [ mismatch, https ] ) {
			// The refusal's own sentence, without the API's next step.
			expect( problemFrom( error, CONFIG.urls, false ) ).toEqual( {
				tone: 'warn',
				message: error.message,
				link: {
					url: CONFIG.urls.settings,
					label: 'Paste a team API key',
				},
			} );
			expect(
				problemFrom( error, { ...CONFIG.urls, settings: '' }, false )
					.link
			).toBeNull();
		}
	} );

	test( 'missing credits, a changed price and the free run', () => {
		const short = creditsProblem(
			estimate( {
				cost: 7,
				available: 4,
				credits_missing: 3,
				purchase_url: 'https://app.unspar.com/billing/buy',
			} )
		);
		expect( short.message ).toBe( 'You need 3 more credits for this run.' );
		expect( short.link ).toEqual( {
			url: 'https://app.unspar.com/billing/buy',
			label: 'Buy credits',
			buy: true,
		} );
		expect( short.blocks ).toBe( true );
		expect(
			creditsProblem( estimate( { credits_missing: 1, cost: 5 } ) )
				.message
		).toBe( 'You need 1 more credit for this run.' );
		expect( creditsProblem( estimate() ) ).toBeNull();
		// A free first run is offered instead.
		expect( creditsProblem( estimate( freeStart() ) ) ).toBeNull();

		expect(
			priceChangeProblem(
				estimate( {
					price_change: {
						reason: 'glossary',
						sentence:
							'The price changed because the glossary or the translation notes changed. The new estimate is 5 credits.',
					},
				} )
			)
		).toEqual( {
			tone: 'warn',
			message:
				'The price changed because the glossary or the translation notes changed. The new estimate is 5 credits.',
		} );
		expect(
			priceChangeProblem(
				estimate( {
					price_change: { reason: 'quality', sentence: 'x' },
				} )
			)
		).toBeNull();
		expect( priceChangeProblem( estimate() ) ).toBeNull();

		expect( freeRunLabels( estimate() ) ).toBeNull();
		expect( freeRunLabels( estimate( freeStart() ) ) ).toEqual( {
			primary: 'Translate 6 pages for free',
			secondary: 'Buy 3 credits and translate all 12',
		} );
		expect(
			freeRunLabels( estimate( { ...freeStart(), purchase_url: null } ) )
				.secondary
		).toBeNull();
	} );

	test( 'waiting for a purchase, and when the balance covers the run', () => {
		expect( purchaseCallout( null ) ).toBeNull();
		expect( purchaseCallout( { status: 'waiting' } ) ).toEqual( {
			tone: 'info',
			message:
				'Waiting for your purchase in the other tab. This updates by itself.',
			check: true,
		} );
		expect( purchaseCallout( { status: 'covered', credits: 25 } ) ).toEqual(
			{ tone: 'ok', message: '25 credits are on your team.' }
		);
		expect( purchaseCallout( { status: 'stopped' } ).check ).toBe( true );

		expect( creditsNeeded( estimate( { cost: 7 } ) ) ).toBe( 7 );
		expect(
			creditsNeeded(
				estimate( { cost: null, available: 2, credits_missing: 3 } )
			)
		).toBe( 5 );
		expect( balanceCovers( { credits: 7 }, 7 ) ).toBe( true );
		expect( balanceCovers( { credits: 6 }, 7 ) ).toBe( false );
		expect( balanceCovers( { credits: null }, 7 ) ).toBe( false );
	} );

	test( 'connecting names the screen to come back to, and the dialog reopens from it', () => {
		const request = {
			selection: { objects: [ { kind: 'post', id: 41 } ] },
			editions: [ 'en' ],
			title: 'Tomaten richtig gießen',
		};
		const options = resumeOptions( request, 'draft', 'standard' );
		expect( options ).toEqual( {
			editions: [ 'en' ],
			source: 'unspar',
			quality: 'standard',
			status: 'draft',
			title: 'Tomaten richtig gießen',
		} );
		expect( connectReturn( CONFIG, request, options ) ).toEqual( {
			screen: 'translations',
			selection: request.selection,
			options,
			filter: { edition: 'en', status: 'missing' },
		} );
		expect(
			connectReturn(
				{ ...CONFIG, screen: 'editor', postId: 41 },
				request,
				options
			)
		).toEqual( {
			screen: 'editor',
			selection: request.selection,
			options,
			post_id: 41,
		} );
		expect(
			connectReturn( { ...CONFIG, screen: 'strings' }, request, options )
				.screen
		).toBe( 'strings' );
		expect(
			connectReturn( { ...CONFIG, screen: 'overview' }, request, options )
		).toEqual( {
			screen: 'overview',
			selection: request.selection,
			options,
		} );
		// Other screens (Jobs, side by side, the post list) come back to Translations.
		expect(
			connectReturn(
				{ ...CONFIG, screen: '', filter: {} },
				request,
				options
			)
		).toEqual( {
			screen: 'translations',
			selection: request.selection,
			options,
		} );

		expect( resumeRequest( CONFIG ) ).toBeNull();
		expect(
			resumeRequest( {
				...CONFIG,
				resume: {
					selection: request.selection,
					editions: [ 'en' ],
					options,
				},
			} )
		).toEqual( {
			selection: request.selection,
			editions: [ 'en' ],
			source: 'unspar',
			title: 'Tomaten richtig gießen',
			options: { status: 'draft', quality: 'standard' },
		} );
		expect(
			resumeRequest( {
				resume: {
					selection: request.selection,
					editions: [ 'en' ],
					options: { status: 'other', quality: 'gold' },
				},
			} ).options
		).toEqual( { status: '', quality: '' } );
		expect(
			resumeRequest( {
				resume: {
					selection: request.selection,
					editions: [ 'en' ],
					options,
					cancelled: true,
				},
			} ).cancelled
		).toBe( true );
		// The types of what was selected come back, so the heading says "1 post" before the estimate answers.
		const counts = { posts: 1, terms: 0, post_types: { post: 1 } };
		expect(
			resumeRequest( {
				resume: {
					selection: request.selection,
					editions: [ 'en' ],
					options,
					counts,
				},
			} ).counts
		).toEqual( counts );
		expect( cancelledProblem().message ).toBe(
			'You cancelled in UnSpar. Nothing was connected.'
		);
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
	 * @param {Object} more `source` (UnSpar's entry), `items` (all sources, instead of By hand and UnSpar), `estimate( call, n )`, `other( call )`.
	 * @return {Object[]} The estimate calls.
	 */
	function answers( more = {} ) {
		const estimates = [];
		apiFetch.respond( ( call ) => {
			if ( call.path === '/sitechorus/v1/sources' ) {
				return {
					items: more.items || [ MANUAL, more.source || unspar() ],
				};
			}
			if ( call.path.startsWith( '/sitechorus/v1/jobs/estimate' ) ) {
				estimates.push( call );
				return more.estimate
					? more.estimate( call, estimates.length )
					: estimate( {
							id: `EST${ estimates.length }`,
							quality: call.data.source_options
								? call.data.source_options.quality
								: null,
							cost:
								call.data.source_options &&
								call.data.source_options.quality === 'standard'
									? 8
									: 4,
						} );
			}
			if ( more.other ) {
				return more.other( call );
			}
			throw new Error( `Unexpected ${ call.path }` );
		} );
		return estimates;
	}

	test( 'a connected UnSpar shows its card, its line, and estimates with the quality', async () => {
		const estimates = answers();
		await show( request );

		const card = container.querySelector(
			'[data-sitechorus-source="unspar"]'
		);
		expect( card.textContent ).toContain(
			'Paid service by UnSpar, free to start. A review pass with Standard. Translates and keeps translations up to date, with your glossary and translation memory.'
		);
		expect( card.textContent ).toContain(
			'Connected to UnSpar (Birkenhof) · 25 credits'
		);
		expect(
			container.querySelector( 'input[value="unspar"]' ).checked
		).toBe( true );
		expect( estimates[ 0 ].data ).toEqual( {
			selection: request.selection,
			editions: [ 'en' ],
			source: 'unspar',
			status: 'publish',
			source_options: { quality: 'economy' },
		} );
		const line = container.querySelector( '[data-sitechorus-estimate]' );
		expect( line.textContent ).toBe(
			'UnSpar counts 9,800 words: 4 credits of your 25. 1,900 words were translated before and are free. Economy quality (one pass). Change quality'
		);
		expect( line.querySelector( 'strong' ).textContent ).toBe(
			'4 credits'
		);
		expect( container.textContent ).toContain(
			'Only the texts of these items go to UnSpar, with your glossary and translation notes, already for the estimate. Nothing is charged until you click Translate.'
		);
		expect( primary().textContent ).toBe( 'Translate 12 posts' );
		expect( primary().disabled ).toBe( false );

		await click( button( 'Change quality' ) );
		expect( estimates ).toHaveLength( 2 );
		expect( estimates[ 1 ].data.source_options ).toEqual( {
			quality: 'standard',
		} );
		expect( estimates[ 1 ].data.previous_estimate ).toBe( 'EST1' );
		expect(
			container.querySelector( '[data-sitechorus-estimate]' ).textContent
		).toBe(
			'UnSpar counts 9,800 words: 8 credits of your 25. 1,900 words were translated before and are free. Standard quality (with a review pass). Change quality'
		);
	} );

	test( 'with UnSpar ready and WordPress AI not checked yet, UnSpar is preselected', async () => {
		const estimates = answers( { items: [ MANUAL, AI, unspar() ] } );
		await show( request );

		expect(
			container.querySelector( 'input[value="unspar"]' ).checked
		).toBe( true );
		expect( estimates.map( ( call ) => call.data.source ) ).toEqual( [
			'unspar',
		] );
		expect(
			container.querySelector( '[data-sitechorus-problem]' )
		).toBeNull();
		expect( primary().textContent ).toBe( 'Translate 12 posts' );
		expect( primary().disabled ).toBe( false );
	} );

	test( 'an estimate the dialog asked for by itself that finds UnSpar not ready moves on without a problem', async () => {
		const estimates = answers( {
			items: [ MANUAL, AI, unspar() ],
			estimate: ( call ) => {
				if ( call.data.source === 'unspar' ) {
					throw {
						code: 'sitechorus_source_unavailable',
						message: 'UnSpar is not ready, so nothing was started.',
						data: {
							status: 409,
							details: {
								source: 'unspar',
								reason: 'connection_ended',
							},
							next_step: {
								text: 'Connect again in Translation sources.',
							},
						},
					};
				}
				return estimate( {
					cost: null,
					unit: 'words',
					available: null,
					credits_missing: null,
					sentence:
						'12 posts, about 9,800 words. Runs with your key; WordPress AI does not report a price.',
				} );
			},
		} );
		await show( request );

		expect( estimates.map( ( call ) => call.data.source ) ).toEqual( [
			'unspar',
			'wordpress-ai',
		] );
		const card = container.querySelector(
			'[data-sitechorus-source="unspar"]'
		);
		expect( card.className ).toContain( 'sc-choice--off' );
		expect( card.textContent ).toContain( 'The UnSpar connection ended.' );
		expect( button( 'Connect UnSpar' ) ).toBeDefined();
		expect(
			container.querySelector( 'input[value="wordpress-ai"]' ).checked
		).toBe( true );
		expect( document.activeElement ).toBe(
			container.querySelector( 'input[value="wordpress-ai"]' )
		);
		expect(
			container.querySelector( '[data-sitechorus-problem]' )
		).toBeNull();
		expect(
			container.querySelector( '[data-sitechorus-estimate]' ).textContent
		).toContain( 'Runs with your key' );
		expect( primary().textContent ).toBe( 'Translate 12 posts' );
		expect( primary().disabled ).toBe( false );
	} );

	test( 'numbers follow the language of the page, not the language of the browser', async () => {
		germanBrowser();
		const items = [
			MANUAL,
			unspar( { team: "Vincent's Team", credits: 801021 } ),
		];
		answers( {
			items,
			estimate: () => estimate( { available: 801021 } ),
		} );
		document.documentElement.lang = 'en-US';
		await show( request );

		const card = () =>
			container.querySelector( '[data-sitechorus-source="unspar"]' )
				.textContent;
		const line = () =>
			container.querySelector( '[data-sitechorus-estimate]' ).textContent;
		expect( card() ).toContain(
			"Connected to UnSpar (Vincent's Team) · 801,021 credits"
		);
		expect( line() ).toContain(
			'UnSpar counts 9,800 words: 4 credits of your 801,021.'
		);

		act( () => root.unmount() );
		root = null;
		container.remove();

		answers( {
			items,
			estimate: () => estimate( { available: 801021 } ),
		} );
		document.documentElement.lang = 'de-DE';
		await show( request );
		expect( card() ).toContain(
			"Connected to UnSpar (Vincent's Team) · 801.021 credits"
		);
		expect( line() ).toContain(
			'UnSpar counts 9.800 words: 4 credits of your 801.021.'
		);
	} );

	test( 'a changed price says why, and the start confirms the new estimate', async () => {
		answers( {
			estimate: ( call, count ) =>
				count === 1
					? estimate()
					: estimate( {
							id: 'EST2',
							cost: 5,
							price_change: {
								reason: 'glossary',
								sentence:
									'The price changed because the glossary or the translation notes changed. The new estimate is 5 credits.',
							},
						} ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					return {
						job: {
							id: 'JOB',
							status: 'done',
							title: 'English',
							progress: { done: 12, total: 12 },
						},
					};
				}
				throw new Error( call.path );
			},
		} );
		await show( request );
		await click( button( 'Change quality' ) );
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toBe(
			'The price changed because the glossary or the translation notes changed. The new estimate is 5 credits.'
		);
		expect( primary().disabled ).toBe( false );
		await click( primary() );
		const startCall = apiFetch.mock.calls
			.map( ( [ call ] ) => call )
			.find( ( call ) => call.path === '/sitechorus/v1/jobs' );
		expect( startCall.data.confirm_estimate ).toBe( 'EST2' );
		expect( startCall.data.source_options ).toEqual( {
			quality: 'standard',
		} );
	} );

	test( 'not connected: greyed with "Connect UnSpar", which goes to UnSpar with the dialog to reopen', async () => {
		const connects = [];
		answers( {
			source: unspar( {
				ready: false,
				reason: 'not_connected',
				team: null,
				credits: null,
			} ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/sources/unspar/connect' ) {
					connects.push( call );
					return {
						authorization_url:
							'https://app.unspar.com/mcp/oauth/authorize?state=x',
					};
				}
				throw new Error( call.path );
			},
		} );
		await show( { ...request, title: '' } );

		const card = container.querySelector(
			'[data-sitechorus-source="unspar"]'
		);
		expect( card.tagName ).toBe( 'DIV' );
		expect( card.className ).toContain( 'sc-choice--off' );
		expect( card.querySelector( 'input' ).disabled ).toBe( true );
		expect( card.textContent ).not.toContain( 'Set up' );
		await click( button( 'Connect UnSpar' ) );
		// jsdom reports the navigation to UnSpar's address as not implemented.
		expect( console ).toHaveErrored();
		expect( connects ).toHaveLength( 1 );
		expect( connects[ 0 ].method ).toBe( 'POST' );
		expect( connects[ 0 ].data ).toEqual( {
			return: {
				screen: 'translations',
				selection: request.selection,
				options: {
					editions: [ 'en' ],
					source: 'unspar',
					quality: 'economy',
					status: 'publish',
				},
				filter: { edition: 'en', status: 'missing' },
			},
		} );
	} );

	test( '"Connect UnSpar" on a site whose admin is on another host warns and links to the key field', async () => {
		const sentence =
			'The one-click connection needs the site and its admin on one address. This site is at www.example.com, but its admin is at admin.example.com. Paste a team API key instead.';
		answers( {
			source: unspar( {
				ready: false,
				reason: 'not_connected',
				team: null,
				credits: null,
			} ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/sources/unspar/connect' ) {
					throw {
						code: 'sitechorus_unspar_address_mismatch',
						message: sentence,
						data: {
							status: 409,
							details: {
								site: 'www.example.com',
								admin: 'admin.example.com',
							},
							next_step: {
								text: 'Send a team API key as api_key instead.',
							},
						},
					};
				}
				throw new Error( call.path );
			},
		} );
		await show( { ...request, title: '' } );
		await click( button( 'Connect UnSpar' ) );

		const callout = container.querySelector( '[data-sitechorus-problem]' );
		expect( callout.className ).toContain( 'sc-callout--warn' );
		expect( callout.querySelector( 'p' ).textContent ).toBe( sentence );
		const link = callout.querySelector( 'a' );
		expect( link.textContent ).toBe( 'Paste a team API key' );
		expect( link.getAttribute( 'href' ) ).toBe( CONFIG.urls.settings );
		// The dialog keeps offering the button: the click explained itself.
		expect( button( 'Connect UnSpar' ) ).toBeDefined();
	} );

	test( 'someone who may not manage is told whom to ask', async () => {
		answers( {
			source: unspar( { ready: false, reason: 'connection_ended' } ),
		} );
		await show( request, { ...CONFIG, canManage: false } );
		const card = container.querySelector(
			'[data-sitechorus-source="unspar"]'
		);
		expect( card.textContent ).toContain( 'The UnSpar connection ended.' );
		expect( card.textContent ).toContain(
			'Ask someone who manages SiteChorus to connect UnSpar.'
		);
		expect( button( 'Connect UnSpar' ) ).toBeUndefined();
	} );

	test( 'a selection only in languages UnSpar does not translate greys its card before asking', async () => {
		const estimates = answers();
		await show( { ...request, editions: [ 'fi' ] } );
		const card = container.querySelector(
			'[data-sitechorus-source="unspar"]'
		);
		expect( card.className ).toContain( 'sc-choice--off' );
		expect( card.textContent ).toContain(
			'UnSpar does not translate into Finnish yet. It translates into English, German, Spanish, French, Italian, Dutch, Portuguese and Polish.'
		);
		expect(
			container.querySelector( 'input[value="manual"]' ).checked
		).toBe( true );
		expect(
			estimates.filter( ( call ) => call.data.source === 'unspar' )
		).toHaveLength( 0 );
	} );

	test( 'one language UnSpar does not translate is left out, and the run covers the others', async () => {
		const starts = [];
		const estimates = answers( {
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					starts.push( call );
					return {
						job: {
							id: 'JOB',
							status: 'running',
							title: 'English',
							progress: { done: 0, total: 12 },
						},
					};
				}
				throw new Error( call.path );
			},
		} );
		await show( { ...request, editions: [ 'en', 'fi' ] } );
		const card = container.querySelector(
			'[data-sitechorus-source="unspar"]'
		);
		expect( card.className ).not.toContain( 'sc-choice--off' );
		expect( card.textContent ).toContain(
			'UnSpar does not translate into Finnish yet, so Finnish is left out of this run.'
		);
		expect(
			container.querySelector( 'input[value="unspar"]' ).checked
		).toBe( true );
		// The estimate, the button and the cost count only the languages it translates into.
		expect( estimates[ 0 ].data.editions ).toEqual( [ 'en' ] );
		expect(
			container.querySelector( '.sc-translate-what' ).textContent
		).toBe( 'Everything missing in English: 12 posts.' );
		await click( primary() );
		expect( starts[ 0 ].data.editions ).toEqual( [ 'en' ] );
		expect(
			container.querySelector( '[data-sitechorus-progress]' ).textContent
		).toContain( 'Translating 12 posts into English.' );
	} );

	test( 'missing credits block the run with "Buy credits" in a new tab', async () => {
		const open = jest.spyOn( window, 'open' ).mockReturnValue( null );
		answers( {
			estimate: () =>
				estimate( {
					cost: 28,
					available: 25,
					credits_missing: 3,
					purchase_url:
						'https://app.unspar.com/billing/buy?credits=3',
				} ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/sources/unspar/balance' ) {
					return { credits: 25, allowance_words: null };
				}
				throw new Error( call.path );
			},
		} );
		await show( request );
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toContain( 'You need 3 more credits for this run.' );
		expect( primary().disabled ).toBe( true );
		await click( button( 'Buy credits' ) );
		expect( open ).toHaveBeenCalledWith(
			'https://app.unspar.com/billing/buy?credits=3',
			'_blank',
			'noopener'
		);
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toContain(
			'Waiting for your purchase in the other tab. This updates by itself.'
		);
		expect( primary().disabled ).toBe( true );
	} );

	test( 'the free first run starts first; buying in a second tab starts the whole run by itself', async () => {
		jest.useFakeTimers();
		const open = jest.spyOn( window, 'open' ).mockReturnValue( null );
		let balance = 0;
		const estimates = answers( {
			estimate: ( call, count ) =>
				count === 1
					? estimate( { id: 'EST1', ...freeStart() } )
					: estimate( { id: 'EST2', cost: 3, available: 25 } ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/sources/unspar/balance' ) {
					return {
						credits: balance,
						allowance_words: { left: 0, total: 5000 },
						checked_at: '2026-11-12T10:00:00Z',
					};
				}
				if ( call.path === '/sitechorus/v1/jobs' ) {
					return {
						job: {
							id: 'JOB',
							status: 'running',
							title: 'English',
							progress: { done: 0, total: 6 },
						},
					};
				}
				throw new Error( call.path );
			},
		} );
		await show( request );

		expect(
			container.querySelector( '[data-sitechorus-estimate]' ).textContent
		).toBe(
			'9,800 words. Your free start covers 5,000 words, enough for the 6 newest pages. The other 6 pages need 3 credits. Economy quality (one pass). Change quality'
		);
		expect(
			container.querySelector( '[data-sitechorus-problem]' )
		).toBeNull();
		expect( primary().textContent ).toBe( 'Translate 6 pages for free' );
		expect( primary().disabled ).toBe( false );
		const buy = button( 'Buy 3 credits and translate all 12' );
		expect( buy ).toBeDefined();

		await click( buy );
		expect( open ).toHaveBeenCalledWith(
			'https://app.unspar.com/billing/buy?credits=3',
			'_blank',
			'noopener'
		);
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toBe(
			'Waiting for your purchase in the other tab. This updates by itself.Check again'
		);
		// The free run stays on offer while the purchase tab is open.
		expect( primary().textContent ).toBe( 'Translate 6 pages for free' );
		expect( primary().disabled ).toBe( false );

		// Nothing bought yet: the balance does not cover the run.
		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		await flush();
		const polls = () =>
			apiFetch.mock.calls.filter(
				( [ call ] ) =>
					call.path === '/sitechorus/v1/sources/unspar/balance'
			).length;
		expect( polls() ).toBe( 1 );
		expect( estimates ).toHaveLength( 1 );

		balance = 25;
		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		await flush();
		expect( polls() ).toBe( 2 );
		// The person confirmed the whole run with the purchase: it starts by
		// itself with that estimate, and no new estimate is asked for.
		expect( estimates ).toHaveLength( 1 );
		const start = apiFetch.mock.calls
			.map( ( [ call ] ) => call )
			.find( ( call ) => call.path === '/sitechorus/v1/jobs' );
		expect( start.data ).toEqual( {
			selection: request.selection,
			editions: [ 'en' ],
			source: 'unspar',
			status: 'publish',
			source_options: { quality: 'economy' },
			confirm_estimate: 'EST1',
		} );
		expect(
			container.querySelector( '[data-sitechorus-progress]' ).textContent
		).toContain( 'Translating 12 posts into English. 0 of 6 done.' );

		// The polling stopped.
		await act( async () => {
			jest.advanceTimersByTime( POLL_MS * 3 );
		} );
		await flush();
		expect( polls() ).toBe( 2 );
	} );

	test( 'a purchase whose estimate expired meanwhile makes a new estimate and asks again', async () => {
		jest.useFakeTimers();
		jest.spyOn( window, 'open' ).mockReturnValue( null );
		let balance = 0;
		const estimates = answers( {
			estimate: ( call, count ) =>
				count === 1
					? estimate( {
							id: 'EST1',
							expires_at: '2020-01-01T00:00:00Z',
							...freeStart(),
						} )
					: estimate( { id: 'EST2', cost: 3, available: 25 } ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/sources/unspar/balance' ) {
					return { credits: balance, allowance_words: null };
				}
				throw new Error( call.path );
			},
		} );
		await show( request );
		await click( button( 'Buy 3 credits and translate all 12' ) );
		balance = 25;
		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		await flush();
		expect( estimates ).toHaveLength( 2 );
		expect(
			apiFetch.mock.calls.filter(
				( [ call ] ) => call.path === '/sitechorus/v1/jobs'
			)
		).toHaveLength( 0 );
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toBe( '25 credits are on your team.' );
		expect( primary().textContent ).toBe( 'Translate 12 posts' );
		expect( primary().disabled ).toBe( false );
	} );

	test( 'the free part starts with its own selection and estimate', async () => {
		const starts = [];
		answers( {
			estimate: () => estimate( { id: 'EST1', ...freeStart() } ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					starts.push( call );
					return {
						job: {
							id: 'JOB',
							status: 'running',
							title: 'English',
							progress: { done: 0, total: 6 },
						},
					};
				}
				throw new Error( call.path );
			},
		} );
		await show( request );
		await click( primary() );
		expect( starts ).toHaveLength( 1 );
		expect( starts[ 0 ].data ).toEqual( {
			selection: freeStart().free_run.selection,
			editions: [ 'en' ],
			source: 'unspar',
			status: 'publish',
			source_options: { quality: 'economy' },
			confirm_estimate: 'FREE1',
		} );
		expect(
			container.querySelector( '[data-sitechorus-progress]' ).textContent
		).toContain( 'Translating 6 pages into English. 0 of 6 done.' );
	} );

	test( 'waiting ends after ten minutes, and "Check again" reads the balance', async () => {
		jest.useFakeTimers();
		jest.spyOn( window, 'open' ).mockReturnValue( null );
		answers( {
			estimate: () => estimate( { id: 'EST1', ...freeStart() } ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/sources/unspar/balance' ) {
					return { credits: 0, allowance_words: null };
				}
				throw new Error( call.path );
			},
		} );
		await show( request );
		await click( button( 'Buy 3 credits and translate all 12' ) );
		await act( async () => {
			jest.advanceTimersByTime( PURCHASE_WAIT_MS + POLL_MS );
		} );
		await flush();
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toContain( 'No purchase arrived in ten minutes.' );
		const before = apiFetch.mock.calls.length;
		await click( button( 'Check again' ) );
		expect( apiFetch.mock.calls.length ).toBe( before + 1 );
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toContain( 'Waiting for your purchase in the other tab.' );
	} );

	test( 'reopened after connecting, it keeps the options and estimates with UnSpar', async () => {
		const estimates = answers();
		const resumed = resumeRequest( {
			resume: {
				selection: request.selection,
				editions: [ 'en' ],
				options: {
					editions: [ 'en' ],
					source: 'unspar',
					status: 'draft',
					quality: 'standard',
				},
			},
		} );
		await show( resumed, {
			...CONFIG,
			choices: { source: 'manual', status: {} },
		} );
		expect(
			container.querySelector( 'input[value="unspar"]' ).checked
		).toBe( true );
		expect( estimates[ 0 ].data ).toEqual( {
			selection: request.selection,
			editions: [ 'en' ],
			source: 'unspar',
			status: 'draft',
			source_options: { quality: 'standard' },
		} );
		expect( container.textContent ).toContain(
			'Translations are saved as drafts.'
		);
	} );

	test( 'back after "Cancel" in UnSpar, the dialog says nothing was connected', async () => {
		answers( {
			source: unspar( {
				ready: false,
				reason: 'not_connected',
				team: null,
				credits: null,
			} ),
		} );
		await show( {
			...resumeRequest( {
				resume: {
					selection: request.selection,
					editions: [ 'en' ],
					options: { editions: [ 'en' ], source: 'unspar' },
					cancelled: true,
				},
			} ),
		} );
		expect(
			container.querySelector( '[data-sitechorus-problem]' ).textContent
		).toBe( 'You cancelled in UnSpar. Nothing was connected.' );
		expect( button( 'Connect UnSpar' ) ).toBeDefined();
	} );

	test( 'a refused start shows a plain sentence with the code in small print', async () => {
		answers( {
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					const error = new Error( 'refused' );
					error.code = 'sitechorus_invalid_parameter';
					error.message =
						'The request body is not valid: source_options is not a valid property of Object.';
					error.data = { status: 400 };
					throw error;
				}
				throw new Error( call.path );
			},
		} );
		await show( request );
		await click( primary() );
		const callout = container.querySelector( '[data-sitechorus-problem]' );
		expect( callout.textContent ).toContain(
			'SiteChorus could not start this. Reload the page and try again.'
		);
		expect( callout.textContent ).not.toContain( 'source_options' );
		expect(
			callout.querySelector( '[data-sitechorus-error-code]' ).textContent
		).toBe( 'Error code for support: sitechorus_invalid_parameter' );
	} );

	test( 'Standard says in its estimate that it is not part of the free start, and the problem keeps only its action', async () => {
		answers( {
			source: unspar( {
				credits: 0,
				allowance_words: { left: 3000, total: 5000 },
			} ),
			estimate: ( call, count ) => {
				const standard =
					call.data.source_options &&
					call.data.source_options.quality === 'standard';
				return estimate( {
					id: `EST${ count }`,
					source_words: 54,
					memory_words: 0,
					quality: standard ? 'standard' : 'economy',
					available: 0,
					free_words: standard ? 0 : 54,
					cost: standard ? 1 : 0,
					credits_missing: standard ? 1 : 0,
					purchase_url: standard ? 'https://unspar.test/buy' : null,
				} );
			},
		} );
		await show( request );
		const line = () =>
			container.querySelector( '[data-sitechorus-estimate]' ).textContent;
		expect( line() ).toContain( 'Your free start covers 54 words.' );
		expect( line() ).not.toContain( 'Standard' );
		await click( button( 'Change quality' ) );
		expect( line() ).toBe(
			'UnSpar counts 54 words. Standard is not part of the free start, so this run needs 1 credit. You have none. Standard quality (with a review pass). Change quality'
		);
		// Said once: the problem below holds only the way to buy credits.
		const problem = container.querySelector( '[data-sitechorus-problem]' );
		expect( problem.classList.contains( 'sc-callout' ) ).toBe( false );
		expect( problem.textContent ).toBe( 'Buy credits' );
		expect( container.textContent ).not.toContain( 'more credit' );
		expect( primary().disabled ).toBe( true );
	} );

	test( 'the finished run says what it cost', async () => {
		jest.useFakeTimers();
		answers( {
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/jobs' ) {
					return {
						job: {
							id: 'JOB',
							status: 'running',
							title: 'English',
							progress: { done: 0, total: 12 },
						},
					};
				}
				if ( call.path === '/sitechorus/v1/jobs/JOB' ) {
					return {
						id: 'JOB',
						status: 'done',
						title: '12 items into English with UnSpar',
						summary: '12 of 12 done.',
						progress: { done: 12, total: 12, failed: 0 },
						cost_sentence: '4,310 words, 3 credits.',
						items: [],
					};
				}
				throw new Error( call.path );
			},
		} );
		await show( request );
		await click( primary() );
		await act( async () => {
			jest.advanceTimersByTime( POLL_MS );
		} );
		await flush();
		expect(
			container.querySelector( '[data-sitechorus-cost]' ).textContent
		).toBe( '4,310 words, 3 credits.' );
	} );

	test( 'in the block editor, "Connect UnSpar" saves the post first and stays when the save fails', async () => {
		const connects = [];
		answers( {
			source: unspar( {
				ready: false,
				reason: 'not_connected',
				team: null,
				credits: null,
			} ),
			other: ( call ) => {
				if ( call.path === '/sitechorus/v1/sources/unspar/connect' ) {
					connects.push( call );
					return {
						authorization_url:
							'https://app.unspar.com/mcp/oauth/authorize?state=x',
					};
				}
				throw new Error( call.path );
			},
		} );
		const save = jest.fn( () =>
			Promise.reject(
				new Error(
					'Your changes could not be saved, so you are still on this page. Save the post, then try again.'
				)
			)
		);
		window.sitechorus = { saveBeforeLeaving: save };
		try {
			await show( request, { ...CONFIG, screen: 'editor', postId: 41 } );
			await click( button( 'Connect UnSpar' ) );
			expect( save ).toHaveBeenCalledTimes( 1 );
			expect( connects ).toHaveLength( 0 );
			expect(
				container.querySelector( '[data-sitechorus-problem]' )
					.textContent
			).toContain( 'Your changes could not be saved' );

			// Saved: then it goes on to UnSpar.
			save.mockImplementation( () => Promise.resolve() );
			await click( button( 'Connect UnSpar' ) );
			expect( console ).toHaveErrored();
			expect( save ).toHaveBeenCalledTimes( 2 );
			expect( connects ).toHaveLength( 1 );
			expect( connects[ 0 ].data.return.screen ).toBe( 'editor' );
		} finally {
			delete window.sitechorus;
		}
	} );
} );
