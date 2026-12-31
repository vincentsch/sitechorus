/**
 * Categories and tags of the post's own language in the block editor.
 *
 * WordPress's panels list, search and add terms through core REST without
 * saying for which post. The page's configuration names the translatable
 * taxonomies of the post type; requests for a list of their terms, and new
 * ones, get the post's ID, and the server answers for the post's language
 * (`CoreRest\PostTermRequests`). When that language changes, the lists the
 * editor remembers are asked for again.
 */
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';

/**
 * Parameter that names the post.
 */
const POST = 'sitechorus_post';

/**
 * A request with one of these already says which terms or whose it means.
 */
const NAMED = [ POST, 'include', 'post', 'edition', 'lang' ];

/**
 * A path without its query, as the server writes routes.
 *
 * @param {string} path Path of a request.
 * @return {string} Route.
 */
function routeOf( path ) {
	return '/' + path.split( '?' )[ 0 ].replace( /^\/+|\/+$/g, '' );
}

/**
 * The path of a request with the post it is for.
 *
 * @param {string} path   Path of a request.
 * @param {Object} config The page's configuration.
 * @return {string} The same path, or with the post's ID when it asks for terms the post can have.
 */
export function pathForPost( path, config ) {
	const route = routeOf( path );
	if (
		! config.taxonomies.some( ( taxonomy ) => taxonomy.route === route )
	) {
		return path;
	}
	const names = Array.from(
		new URLSearchParams( path.split( '?' )[ 1 ] || '' ).keys()
	).map( ( name ) => name.replace( /\[.*$/, '' ) );
	if ( names.some( ( name ) => NAMED.includes( name ) ) ) {
		return path;
	}
	return `${ path }${ path.includes( '?' ) ? '&' : '?' }${ POST }=${
		config.postId
	}`;
}

/**
 * Asks for the lists of terms again.
 *
 * @param {Object} config The page's configuration.
 */
export function refreshTerms( config ) {
	( config.taxonomies || [] ).forEach( ( { slug } ) =>
		// Nothing received, but every remembered list of the taxonomy is out of date.
		dispatch( 'core' ).receiveEntityRecords(
			'taxonomy',
			slug,
			[],
			undefined,
			true
		)
	);
}

/**
 * Asks for the terms the post has now. When its language changes, the
 * default category WordPress gave it changes too, and the editor would go
 * on showing the old one as chosen. What a person ticked and did not save
 * yet stays ticked.
 *
 * @param {Object} config The page's configuration.
 * @return {Promise|undefined} When it is done.
 */
export function refreshPostTerms( config ) {
	const fields = ( config.taxonomies || [] ).map( ( { field } ) => field );
	if ( ! config.route || fields.length === 0 ) {
		return undefined;
	}
	return apiFetch( {
		path: `${ config.route }?context=edit&_fields=id,${ fields.join( ',' ) }`,
	} )
		.then( ( post ) =>
			dispatch( 'core' ).receiveEntityRecords(
				'postType',
				config.postType,
				post
			)
		)
		.catch( () => {} );
}

/**
 * The step of the editor's requests that names the post. It also looks at
 * the answer to a save: a term nobody chose, such as the default category
 * WordPress gives a post without one, is not in the lists yet when it is
 * in another language, and leaves them when it gave way to one of the
 * post's own.
 *
 * @param {Object} config The page's configuration.
 * @return {Function} Middleware for `apiFetch.use()`.
 */
export function termRequests( config ) {
	return ( options, next ) => {
		if ( typeof options.path !== 'string' ) {
			return next( options );
		}
		if (
			routeOf( options.path ) !== config.route ||
			( options.method || 'GET' ) === 'GET'
		) {
			const path = pathForPost( options.path, config );
			return next(
				path === options.path ? options : { ...options, path }
			);
		}

		const chosen = config.taxonomies.map(
			( { field } ) =>
				( options.data && options.data[ field ] ) ||
				select( 'core/editor' ).getCurrentPostAttribute( field ) ||
				[]
		);
		return next( options ).then( ( post ) => {
			const other = config.taxonomies.some( ( { field }, index ) => {
				const has = post && post[ field ];
				return (
					Array.isArray( has ) &&
					( has.length !== chosen[ index ].length ||
						has.some(
							( term ) => ! chosen[ index ].includes( term )
						) )
				);
			} );
			if ( other ) {
				refreshTerms( config );
			}
			return post;
		} );
	};
}
