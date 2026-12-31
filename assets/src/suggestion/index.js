/**
 * The suggestion bar: one small bar for visitors whose browser prefers
 * another live language of the site over the page's language. It never
 * redirects, makes no request and sets no cookie. All texts come from the
 * page (the JSON in #sitechorus-suggest-data), so the script has none.
 */

const KEY = 'sitechorus:suggest:';
const NINETY_DAYS = 90 * 864e5;
const NAME = 'sitechorus-suggest';
const CSS =
	`.${ NAME }{position:fixed;inset-inline:0;z-index:99999;display:flex;flex-wrap:wrap;align-items:center;gap:.5em 1em;padding:.75em 1em;background:var(--${ NAME }-bg,#1e1e1e);color:var(--${ NAME }-fg,#fff);font:inherit;--${ NAME }-y:100%}` +
	`.${ NAME }--bottom{inset-block-end:0}` +
	`.${ NAME }--top{inset-block-start:0;--${ NAME }-y:-100%}` +
	`.${ NAME } p{margin:0}` +
	`.${ NAME } a,.${ NAME } button{display:inline-flex;align-items:center;min-block-size:44px;padding:0 1em;border:1px solid;background:none;color:inherit;font:inherit;text-decoration:none;cursor:pointer}` +
	`.${ NAME } :focus-visible{outline:2px solid;outline-offset:2px}` +
	`@media (prefers-reduced-motion:no-preference){.${ NAME }{animation:${ NAME } .3s ease-out}}` +
	`@keyframes ${ NAME }{from{transform:translateY(var(--${ NAME }-y))}}`;

const lower = ( tag ) => String( tag ).toLowerCase();
const base = ( tag ) => lower( tag ).split( '-' )[ 0 ];

/**
 * Decides which language to suggest, if any.
 *
 * @param {Object}   data             The page's suggestion data.
 * @param {string[]} browserLanguages The browser's languages, preferred first.
 * @param {Object}   alternates       The page's alternates: lowercase hreflang to address.
 * @param {number}   now              The time in milliseconds since the epoch.
 * @param {?Storage} storage          localStorage, when the browser allows it.
 * @return {?Object} The language with the address and message to show, or null.
 */
export function choose( data, browserLanguages, alternates, now, storage ) {
	const languages = ( data && data.languages ) || [];
	for ( const wanted of browserLanguages ) {
		const matches = languages.filter(
			( language ) => base( language.tag ) === base( wanted )
		);
		if ( ! matches.length ) {
			continue;
		}
		if ( base( wanted ) === base( data.page ) ) {
			return null;
		}
		const language =
			matches.find(
				( candidate ) => lower( candidate.tag ) === lower( wanted )
			) || matches[ 0 ];
		const url = alternates[ lower( language.tag ) ];
		let dismissed;
		try {
			dismissed = storage.getItem( KEY + language.tag );
		} catch {}
		if ( ( ! url && ! data.home ) || now - dismissed < NINETY_DAYS ) {
			return null;
		}
		return {
			...language,
			url: url || language.url,
			message: url ? language.message : language.home_message,
		};
	}
	return null;
}

function remember( storage, tag ) {
	try {
		storage.setItem( KEY + tag, String( Date.now() ) );
	} catch {}
}

function element( doc, name, text, className ) {
	const node = doc.createElement( name );
	node.textContent = text;
	if ( className ) {
		node.className = `${ NAME }__${ className }`;
	}
	return node;
}

/**
 * Appends the bar for a chosen language at the end of body. The region is
 * added empty and filled a moment later, so it is announced once. An empty
 * block of the bar's height at the page's end (or start, for the top bar)
 * keeps the fixed bar from covering the last lines of a short page.
 *
 * @param {Object}   choice   What choose() returned.
 * @param {string}   position "bottom" or "top".
 * @param {Document} doc      The document.
 * @param {?Storage} storage  localStorage, when the browser allows it.
 * @return {HTMLElement} The bar.
 */
export function show( choice, position, doc = document, storage = null ) {
	if ( ! doc.getElementById( NAME + '-style' ) ) {
		const style = element( doc, 'style', CSS );
		style.id = NAME + '-style';
		doc.head.append( style );
	}
	const top = position === 'top';
	const bar = doc.createElement( 'div' );
	bar.className = `${ NAME } ${ NAME }--${ top ? 'top' : 'bottom' }`;
	const space = doc.createElement( 'div' );
	const fit = () => ( space.style.height = bar.offsetHeight + 'px' );
	space.className = NAME + '__space';
	space.setAttribute( 'aria-hidden', 'true' );
	doc.body[ top ? 'prepend' : 'append' ]( space );
	for ( const [ name, value ] of [
		[ 'role', 'region' ],
		[ 'aria-label', choice.label ],
		[ 'aria-live', 'polite' ],
		// The language of the texts: the suggested one, or English when no translation is installed.
		[ 'lang', choice.lang || choice.tag ],
		[ 'dir', choice.dir === 'rtl' ? 'rtl' : 'ltr' ],
	] ) {
		bar.setAttribute( name, value );
	}
	doc.body.append( bar );

	setTimeout( () => {
		const go = element( doc, 'a', choice.go, 'go' );
		const close = element( doc, 'button', choice.close, 'close' );
		go.href = choice.url;
		go.hreflang = choice.tag;
		go.addEventListener( 'click', () => remember( storage, choice.tag ) );
		close.type = 'button';
		close.addEventListener( 'click', () => {
			remember( storage, choice.tag );
			bar.remove();
			space.remove();
		} );
		bar.append( element( doc, 'p', choice.message ), go, close );
		fit();
		const Observer = doc.defaultView && doc.defaultView.ResizeObserver;
		if ( Observer ) {
			new Observer( fit ).observe( bar );
		}
	}, 100 );

	return bar;
}

/**
 * Reads the page's data and shows the bar when a language fits.
 *
 * @param {Document} doc The document.
 * @param {Object}   nav The navigator.
 * @return {?HTMLElement} The bar, or null.
 */
export function run( doc = document, nav = navigator ) {
	let data;
	let storage = null;
	try {
		data = JSON.parse( doc.getElementById( NAME + '-data' ).textContent );
	} catch {
		return null;
	}
	try {
		storage = doc.defaultView.localStorage;
	} catch {}
	const alternates = {};
	doc.head
		.querySelectorAll( 'link[rel~="alternate"][hreflang]' )
		.forEach( ( link ) => {
			alternates[ lower( link.hreflang ) ] = link.href;
		} );
	const choice = choose(
		data,
		nav.languages && nav.languages.length
			? nav.languages
			: [ nav.language ],
		alternates,
		Date.now(),
		storage
	);
	return choice && show( choice, data.position, doc, storage );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', () => run() );
} else {
	run();
}
