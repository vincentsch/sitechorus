/**
 * The Translate dialog with images: only sources that translate image
 * texts, no publish choice for a run of images alone, the sentence that
 * names the images, By hand never copies them, and a finished image's line
 * links to the image.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { TranslateDialog, POLL_MS } from '../../assets/src/translate/dialog';
import {
	directPairs,
	forMedia,
	imagesSentence,
	mediaThenLines,
	namesMedia,
	onlyMedia,
	primaryLabel,
	runningPhrase,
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
	capabilities: { strings: false, media: false },
};
const AI = {
	id: 'wordpress-ai',
	label: 'WordPress AI',
	ready: true,
	paid: true,
	runnable: true,
	capabilities: { strings: true, media: true },
};

const CONFIG = {
	editions: {
		en: { name: 'English', live: true, rule: 'publish' },
		fr: { name: 'French', live: true, rule: 'publish' },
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
 * An estimate of a run of two images, as `POST /jobs/estimate` answers.
 *
 * @param {Object} more Fields to change.
 * @return {Object} Estimate.
 */
function estimate( more = {} ) {
	return {
		id: '01JD5A7K3Q8R2M4N6P8S0T2V4W',
		words: 14,
		segments: 4,
		cost: null,
		unit: 'words',
		paid: true,
		kept: 0,
		posts: 0,
		terms: 0,
		strings: 0,
		media: 2,
		items: { total: 2, create: 2, update: 0 },
		work_objects: 2,
		work_editions: 1,
		sentence:
			'2 images, about 14 words. Runs with your key; WordPress AI does not report a price.',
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

async function show( request ) {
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

function primary() {
	return container.querySelector( 'button.is-primary' );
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
	test( 'images go only to sources that translate their texts', () => {
		expect( forMedia( [ MANUAL, AI, { id: 'x' } ] ) ).toEqual( [ AI ] );
	} );

	test( 'a selection names images, or is of images alone', () => {
		const images = {
			objects: [
				{ kind: 'media', id: 12 },
				{ kind: 'media', id: 13 },
			],
		};
		const mixed = {
			objects: [
				{ kind: 'post', id: 41 },
				{ kind: 'media', id: 12 },
			],
		};
		const missing = {
			media: { filter: { edition: 'en', status: 'missing' } },
		};

		expect( namesMedia( images ) ).toBe( true );
		expect( namesMedia( mixed ) ).toBe( true );
		expect( namesMedia( missing ) ).toBe( true );
		expect( namesMedia( { ids: [ 41 ] } ) ).toBe( false );
		expect( namesMedia( null ) ).toBe( false );
		expect( onlyMedia( images ) ).toBe( true );
		expect( onlyMedia( missing ) ).toBe( true );
		expect( onlyMedia( mixed ) ).toBe( false );
		expect( onlyMedia( { objects: [] } ) ).toBe( false );
	} );

	test( 'the first sentence names the images', () => {
		expect(
			whatSentence(
				{
					selection: {
						media: { filter: { edition: 'en', status: 'missing' } },
					},
				},
				'English',
				estimate( { media: 12, work_objects: 12 } )
			)
		).toBe( 'Image texts missing in English: 12 images.' );
		expect(
			whatSentence(
				{ selection: { media: { ids: [ 12, 13 ] } } },
				'English',
				null
			)
		).toBe( '2 images into English.' );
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
				'English and French',
				estimate()
			)
		).toBe( '2 images into English and French.' );
		expect(
			whatSentence(
				{
					selection: { objects: [ { kind: 'media', id: 12 } ] },
					title: 'Bread box',
				},
				'English',
				null
			)
		).toBe( '"Bread box" into English.' );
		// Posts with their images: the posts are what was selected, and the images come along in a sentence of their own.
		const posts = estimate( {
			posts: 3,
			post_types: { post: 3 },
			media: 2,
			media_items: 2,
			items: { total: 5, create: 5, update: 0 },
			work_objects: 3,
		} );
		expect(
			whatSentence(
				{ selection: { filter: { edition: 'en', status: 'missing' } } },
				'English',
				posts
			)
		).toBe( 'Everything missing in English: 3 posts.' );
		expect( imagesSentence( posts ) ).toBe(
			'Also the texts of 2 images these posts use.'
		);
		expect( primaryLabel( 'wordpress-ai', posts ) ).toBe(
			'Translate 3 posts'
		);
		// Images selected on their own are named as images, with no sentence about images coming along.
		expect( imagesSentence( estimate() ) ).toBe( '' );
	} );

	test( 'when the posts are up to date and only their images have work, the button names the images', () => {
		// The posts were translated before their images had texts, so the run only fills the images' texts.
		const images = estimate( {
			posts: 3,
			post_types: { post: 3 },
			media: 2,
			media_items: 2,
			items: { total: 5, create: 2, update: 0 },
			work_objects: 0,
		} );
		// The images are all the run does, so the first sentence names them too, and no sentence of their own does.
		expect(
			whatSentence(
				{ selection: { ids: [ 41, 42, 43 ] } },
				'English',
				images
			)
		).toBe( '2 images into English.' );
		expect( imagesSentence( images ) ).toBe( '' );
		expect( primaryLabel( 'wordpress-ai', images ) ).toBe(
			'Translate 2 images'
		);
		// The line while it works says the same.
		expect( runningPhrase( images, 2 ) ).toBe( '2 images' );
		expect(
			primaryLabel( 'wordpress-ai', {
				...images,
				media_items: 6,
				items: { total: 15, create: 6, update: 0 },
				work_editions: 3,
			} )
		).toBe( 'Translate 2 images into 3 languages' );
		// Nothing to do has no button.
		expect(
			primaryLabel( 'wordpress-ai', {
				...images,
				media_items: 0,
				items: { total: 3, create: 0, update: 0 },
			} )
		).toBeNull();
	} );

	test( 'By hand never copies images, which it does not translate', async () => {
		const list = jest.fn();

		expect(
			await directPairs(
				{
					selection: { objects: [ { kind: 'media', id: 12 } ] },
					editions: [ 'en' ],
				},
				list,
				20
			)
		).toBeNull();
		expect(
			await directPairs(
				{
					selection: {
						media: { filter: { edition: 'en', status: 'missing' } },
					},
					editions: [ 'en' ],
				},
				list,
				20
			)
		).toBeNull();
		expect( list ).not.toHaveBeenCalled();
	} );

	test( 'a run of images alone says what happens with the texts', () => {
		expect( mediaThenLines() ).toEqual( [
			"Each image's texts show on its pages in these languages as soon as they are translated. Texts the images already have in these languages are kept.",
		] );
	} );
} );

describe( 'the dialog', () => {
	const request = {
		selection: { media: { filter: { edition: 'en', status: 'missing' } } },
		editions: [ 'en' ],
		from: 'overview',
	};

	test( 'offers only sources that translate image texts, with no publish choice', async () => {
		const estimates = [];
		apiFetch.respond( ( call ) => {
			if ( call.path === '/sitechorus/v1/sources' ) {
				return { items: [ MANUAL, AI ] };
			}
			if ( call.path.startsWith( '/sitechorus/v1/jobs/estimate' ) ) {
				estimates.push( call );
				return estimate();
			}
			throw new Error( `Unexpected ${ call.path }` );
		} );
		await show( request );

		const cards = Array.from(
			container.querySelectorAll( '.sc-choice b' )
		).map( ( title ) => title.textContent );
		expect( cards ).toEqual( [ 'WordPress AI' ] );
		expect( container.textContent ).toContain(
			'Image texts missing in English: 2 images.'
		);
		expect(
			container.querySelector( '[data-sitechorus-estimate]' ).textContent
		).toContain( '2 images, about 14 words.' );
		expect( estimates[ 0 ].data ).toEqual( {
			selection: request.selection,
			editions: [ 'en' ],
			source: 'wordpress-ai',
		} );
		expect( container.textContent ).toContain(
			'Texts the images already have in these languages are kept.'
		);
		expect( container.textContent ).not.toContain(
			'Translations are published right away.'
		);
		expect( primary().textContent ).toBe( 'Translate 2 images' );
	} );

	test( 'says so when no source translates image texts', async () => {
		apiFetch.respond( ( call ) => {
			if ( call.path === '/sitechorus/v1/sources' ) {
				return { items: [ MANUAL ] };
			}
			throw new Error( `Unexpected ${ call.path }` );
		} );
		await show( request );

		expect( container.querySelectorAll( '.sc-choice' ) ).toHaveLength( 0 );
		expect( container.textContent ).toContain(
			'No translation source of this site translates the texts of images.'
		);
	} );

	test( 'a finished image links to the image', async () => {
		jest.useFakeTimers();
		apiFetch.respond( ( call ) => {
			if ( call.path === '/sitechorus/v1/sources' ) {
				return { items: [ AI ] };
			}
			if ( call.path.startsWith( '/sitechorus/v1/jobs/estimate' ) ) {
				return estimate();
			}
			if ( call.path === '/sitechorus/v1/jobs' ) {
				return {
					job: {
						id: '01JD5A7K3Q8R2M4N6P8S0T2V4X',
						status: 'queued',
						progress: { done: 0, total: 2 },
						items: [],
					},
				};
			}
			if ( call.path.startsWith( '/sitechorus/v1/jobs/' ) ) {
				return {
					id: '01JD5A7K3Q8R2M4N6P8S0T2V4X',
					status: 'done',
					progress: { done: 1, total: 1 },
					items: [
						{
							id: '01JD5A9Q2B7C4D6E8F0G1H3J5K',
							object: { kind: 'media', id: 12 },
							post: null,
							title: 'Bread box',
							edition: 'en',
							translation: null,
							status: 'done',
							note: 'Translated the alt text and title.',
							error: null,
						},
					],
				};
			}
			throw new Error( `Unexpected ${ call.path }` );
		} );
		await show( request );

		await act( async () => {
			primary().click();
		} );
		await flush();
		await act( async () => {
			jest.advanceTimersByTime( POLL_MS + 10 );
		} );
		await flush();

		const link = Array.from( container.querySelectorAll( 'a' ) ).find(
			( anchor ) => anchor.textContent.includes( 'Bread box' )
		);
		expect( link ).toBeDefined();
		expect( link.getAttribute( 'href' ) ).toBe(
			'/wp-admin/post.php?action=edit&post=12'
		);
	} );
} );
