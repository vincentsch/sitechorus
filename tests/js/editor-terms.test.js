/**
 * Categories and tags of the post's own language in the block editor:
 * which requests name the post, and when the lists are asked for again.
 */
import apiFetch from '@wordpress/api-fetch';
import { actions, resetEditor, setEditor } from '@wordpress/data';
import {
	pathForPost,
	refreshPostTerms,
	refreshTerms,
	termRequests,
} from '../../assets/src/editor/terms';

const CONFIG = {
	postId: 41,
	postType: 'post',
	postEdition: 'de',
	route: '/wp/v2/posts/41',
	taxonomies: [
		{
			slug: 'category',
			field: 'categories',
			route: '/wp/v2/categories',
		},
		{ slug: 'post_tag', field: 'tags', route: '/wp/v2/tags' },
	],
};

beforeEach( () => {
	resetEditor();
	actions.receiveEntityRecords.mockClear();
} );

/**
 * The options a request reaches the next step with.
 *
 * @param {Object} options Options of the request.
 * @param {*}      answer  What the server answers.
 * @return {Promise<Object>} The options.
 */
async function sent( options, answer = [] ) {
	const next = jest.fn( () => Promise.resolve( answer ) );
	expect( await termRequests( CONFIG )( options, next ) ).toBe( answer );
	expect( next ).toHaveBeenCalledTimes( 1 );
	return next.mock.calls[ 0 ][ 0 ];
}

test( 'lists of terms, searches and new terms name the post', async () => {
	expect(
		pathForPost( '/wp/v2/categories?per_page=100&orderby=name', CONFIG )
	).toBe( '/wp/v2/categories?per_page=100&orderby=name&sitechorus_post=41' );
	expect( pathForPost( 'wp/v2/tags/', CONFIG ) ).toBe(
		'wp/v2/tags/?sitechorus_post=41'
	);

	const data = { name: 'Beete' };
	expect(
		await sent( { path: '/wp/v2/tags', method: 'POST', data } )
	).toEqual( {
		path: '/wp/v2/tags?sitechorus_post=41',
		method: 'POST',
		data,
	} );
} );

test( 'a request that already says whose terms it means stays as it is', async () => {
	const paths = [
		// The same request again, for the next page of a long list.
		'/wp/v2/categories?per_page=100&page=2&sitechorus_post=41',
		// The terms the post has, by ID.
		'/wp/v2/tags?include=7%2C9&per_page=-1',
		'/wp/v2/tags?include%5B0%5D=7',
		'/wp/v2/tags?post=41',
		'/wp/v2/tags?lang=en',
		'/wp/v2/tags?edition=en',
		// One term, another taxonomy, other content.
		'/wp/v2/categories/7',
		'/wp/v2/colors?per_page=100',
		'/wp/v2/posts?per_page=100',
	];
	for ( const path of paths ) {
		const options = { path };
		expect( await sent( options ) ).toBe( options );
	}
	const next = { url: 'https://example.org/wp-json/wp/v2/tags?page=2' };
	expect( await sent( next ) ).toBe( next );
} );

test( 'a term nobody chose brings the lists up to date after a save', async () => {
	const save = ( data, answer ) =>
		sent( { path: '/wp/v2/posts/41', method: 'PUT', data }, answer );
	setEditor( { saved: { categories: [ 7 ], tags: [] } } );

	await save( { title: 'Beete' }, { categories: [ 7 ], tags: [] } );
	await save( { categories: [ 7, 8 ] }, { categories: [ 7, 8 ], tags: [] } );
	expect( actions.receiveEntityRecords ).not.toHaveBeenCalled();

	// The site's default category, in another language.
	setEditor( { saved: { categories: [], tags: [] } } );
	await save( { status: 'publish' }, { categories: [ 1 ], tags: [] } );
	expect( actions.receiveEntityRecords.mock.calls ).toEqual( [
		[ 'taxonomy', 'category', [], undefined, true ],
		[ 'taxonomy', 'post_tag', [], undefined, true ],
	] );
} );

test( 'nothing is asked for again where no taxonomy is translated', () => {
	refreshTerms( {} );
	refreshTerms( { taxonomies: [] } );
	expect( actions.receiveEntityRecords ).not.toHaveBeenCalled();
} );

test( 'the lists follow the post to another language', () => {
	window.sitechorusEditorConfig = CONFIG;
	apiFetch.use.mockClear();
	jest.isolateModules( () => {
		const { showEdition } = require( '../../assets/src/editor/index' );
		const data = require( '@wordpress/data' );
		const fetch = require( '@wordpress/api-fetch' );
		expect( fetch.use ).toHaveBeenCalledTimes( 1 );

		showEdition( 'de' );
		expect( data.actions.receiveEntityRecords ).not.toHaveBeenCalled();
		showEdition( 'en' );
		expect( data.actions.receiveEntityRecords ).toHaveBeenCalledTimes( 2 );
	} );
	delete window.sitechorusEditorConfig;
} );

test( 'after a change of language the editor hears which terms the post has', async () => {
	const post = { id: 41, categories: [ 5 ], tags: [] };
	apiFetch.respond( () => post );
	await refreshPostTerms( CONFIG );
	expect( apiFetch ).toHaveBeenLastCalledWith( {
		path: '/wp/v2/posts/41?context=edit&_fields=id,categories,tags',
	} );
	expect( actions.receiveEntityRecords ).toHaveBeenLastCalledWith(
		'postType',
		'post',
		post
	);

	// Without an answer the editor keeps what it has.
	actions.receiveEntityRecords.mockClear();
	apiFetch.respond( () => {
		throw new Error( 'Offline.' );
	} );
	await refreshPostTerms( CONFIG );
	expect( actions.receiveEntityRecords ).not.toHaveBeenCalled();

	// A post type without translatable taxonomies has nothing to ask for.
	expect( refreshPostTerms( { ...CONFIG, taxonomies: [] } ) ).toBeUndefined();
} );
