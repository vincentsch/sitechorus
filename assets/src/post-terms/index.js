/**
 * Categories and tags of a post's own language in the classic editor, quick
 * edit and bulk edit.
 *
 * WordPress's requests for tag suggestions, the most used terms and new
 * categories do not say for which post they are. This names it, and the
 * server answers for its language (`Editor\PostTermBoxes`). A post list
 * prints one set of categories for all its rows, so this shows those of the
 * row's language. PHP prints `window.sitechorusPostTerms` before it.
 */

const LANGUAGE_FIELD = 'sitechorus_language';

/**
 * What to add to one of WordPress's requests to name the post it is for.
 *
 * @param {string}                          data       The request's data as a query string.
 * @param {string[]}                        taxonomies Translatable taxonomies of the post type.
 * @param {{post:number,language?:string}?} target     The post, and the language quick edit is about to give it.
 * @return {string} More data; empty for other requests.
 */
export function namePost( data, taxonomies, target ) {
	const params = new URLSearchParams( data );
	const action = params.get( 'action' ) || '';
	let taxonomy = '';
	if ( action === 'ajax-tag-search' || action === 'get-tagcloud' ) {
		taxonomy = params.get( 'tax' );
	} else if ( action.startsWith( 'add-' ) ) {
		taxonomy = action.slice( 'add-'.length );
	}
	if ( ! target || ! target.post || ! taxonomies.includes( taxonomy ) ) {
		return '';
	}
	const language = target.language
		? `&${ LANGUAGE_FIELD }=${ encodeURIComponent( target.language ) }`
		: '';
	return `&sitechorus_post=${ target.post }${ language }`;
}

/**
 * Shows some of a list's terms, with the parents that hold them.
 *
 * @param {HTMLElement} list  A `ul` of terms.
 * @param {Function}    shown Whether a term is shown: ( checkbox ).
 * @return {boolean} Whether one is.
 */
function showItems( list, shown ) {
	return Array.from( list.children )
		.map( ( item ) => {
			const box = item.querySelector( 'input[type="checkbox"]' );
			const below = item.querySelector( 'ul' );
			const holds = Boolean( below ) && showItems( below, shown );
			item.hidden = ! holds && Boolean( box ) && ! shown( box );
			return ! item.hidden;
		} )
		.some( Boolean );
}

/**
 * Follows quick edit and bulk edit.
 *
 * @param {Object} inlineEdit WordPress's `inlineEditPost`.
 * @param {Object} config     `window.sitechorusPostTerms`.
 * @return {Function} The post a request is for right now.
 */
export function followPostList( inlineEdit, config ) {
	const languages = new Map();
	Object.keys( config.terms ).forEach( ( language ) =>
		config.terms[ language ].forEach( ( term ) =>
			languages.set( String( term ), language )
		)
	);

	let form = null;
	let posts = [];
	// The terms that were checked when the form opened stay in sight.
	let kept = new Set();

	const field = () =>
		form.querySelector(
			`select[name="${ LANGUAGE_FIELD }"]:not(:disabled)`
		);

	const languageOf = ( post ) => {
		const cell = document.querySelector(
			`#post-${ post } [data-sitechorus-language]`
		);
		return cell ? cell.getAttribute( 'data-sitechorus-language' ) : '';
	};

	// The language chosen in quick edit, or the one all posts share; empty when they differ.
	const language = () => {
		if ( field() ) {
			return field().value;
		}
		const used = new Set( posts.map( languageOf ) );
		return used.size === 1 ? Array.from( used )[ 0 ] : '';
	};

	const show = () => {
		const current = language();
		form.querySelectorAll( 'ul.cat-checklist' ).forEach( ( list ) => {
			const translated = config.taxonomies.some( ( taxonomy ) =>
				list.classList.contains( `${ taxonomy }-checklist` )
			);
			if ( translated ) {
				showItems(
					list,
					( box ) =>
						! current ||
						kept.has( box ) ||
						( languages.get( box.value ) || config.main ) ===
							current
				);
			}
		} );
	};

	const open = ( opened, edited ) => {
		form = opened;
		posts = edited;
		if ( form ) {
			kept = new Set(
				Array.from(
					form.querySelectorAll( '.cat-checklist input' )
				).filter( ( box ) => box.checked || box.indeterminate )
			);
			show();
		}
	};

	const checkedPosts = () =>
		Array.from(
			document.querySelectorAll(
				'#the-list .check-column input[type="checkbox"]:checked'
			)
		).map( ( box ) => box.value );

	const { edit, setBulk } = inlineEdit;
	inlineEdit.edit = function ( id ) {
		const result = edit.apply( this, arguments );
		const post = String( typeof id === 'object' ? this.getId( id ) : id );
		open( document.getElementById( `edit-${ post }` ), [ post ] );
		return result;
	};
	inlineEdit.setBulk = function () {
		const result = setBulk.apply( this, arguments );
		open( document.getElementById( 'bulk-edit' ), checkedPosts() );
		return result;
	};

	document.addEventListener( 'change', ( event ) => {
		if ( form && event.target === field() ) {
			show();
		}
	} );
	// A post taken out of a bulk edit: WordPress unchecks it first.
	document.addEventListener( 'click', ( event ) => {
		if (
			form &&
			form.id === 'bulk-edit' &&
			event.target.closest( '.ntdelbutton' )
		) {
			posts = checkedPosts();
			show();
		}
	} );

	return () => {
		if ( ! form || ( posts.length !== 1 && ! language() ) ) {
			return null;
		}
		return {
			post: Number( posts[ 0 ] ),
			language: field() ? field().value : '',
		};
	};
}

/**
 * Starts naming the post in WordPress's requests.
 *
 * @param {Object} jQuery     jQuery, which sends them.
 * @param {Object} config     `window.sitechorusPostTerms`.
 * @param {Object} inlineEdit WordPress's `inlineEditPost` on a post list.
 */
export function startPostTerms( jQuery, config, inlineEdit ) {
	const target =
		! config.post && inlineEdit
			? followPostList( inlineEdit, config )
			: () => config;
	jQuery.ajaxPrefilter( ( options ) => {
		if ( typeof options.data === 'string' ) {
			options.data += namePost(
				options.data,
				config.taxonomies,
				target()
			);
		}
	} );
}

if ( typeof window !== 'undefined' && window.sitechorusPostTerms ) {
	startPostTerms(
		window.jQuery,
		window.sitechorusPostTerms,
		window.inlineEditPost
	);
}
