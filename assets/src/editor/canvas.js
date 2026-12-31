/**
 * The editor canvas in the post's language (`ux.md` 5.8): `lang` and
 * `dir` on the canvas iframe's document, or on the editor's content
 * wrappers when the canvas is not iframed, so spelling, hyphenation,
 * quotes and right-to-left text follow the page's language.
 */

/**
 * Sets an attribute when it differs.
 *
 * @param {Element} element Element.
 * @param {string}  name    Attribute.
 * @param {string}  value   Value.
 */
function setAttribute( element, name, value ) {
	if ( element.getAttribute( name ) !== value ) {
		element.setAttribute( name, value );
	}
}

/**
 * Gives the canvas a language and direction.
 *
 * @param {string}   language  Language tag, such as `de-DE`.
 * @param {string}   direction `ltr` or `rtl`.
 * @param {Document} root      The editor's document.
 * @return {HTMLIFrameElement|null} The canvas iframe, when there is one.
 */
export function applyCanvasLanguage( language, direction, root = document ) {
	const frame = root.querySelector( 'iframe[name="editor-canvas"]' );
	let targets;
	if ( frame ) {
		const inner = frame.contentDocument;
		targets =
			inner && inner.documentElement
				? [ inner.documentElement, inner.body ]
				: [];
	} else {
		targets = Array.from(
			root.querySelectorAll( '.editor-styles-wrapper' )
		);
	}
	targets.filter( Boolean ).forEach( ( element ) => {
		setAttribute( element, 'lang', language );
		setAttribute( element, 'dir', direction === 'rtl' ? 'rtl' : 'ltr' );
	} );
	return frame;
}

/**
 * Keeps the canvas in the language `read()` gives, also when the editor
 * adds or reloads the canvas or sets the canvas document's own direction
 * as it loads. The page's changes are gathered to one check per frame.
 *
 * @param {Function} read Gives `{ language, direction }`, or null.
 * @param {Document} root The editor's document.
 * @return {{refresh: Function, stop: Function}} `refresh()` applies at once; `stop()` ends watching.
 */
export function watchCanvasLanguage( read, root = document ) {
	const view = root.defaultView || window;
	let frame = null;
	let inner = null;
	let queued = false;

	const schedule = () => {
		if ( ! queued ) {
			queued = true;
			view.requestAnimationFrame( refresh );
		}
	};
	const observer = new view.MutationObserver( schedule );
	// The canvas document's `lang` and `dir`, which the editor may set too.
	const innerObserver = new view.MutationObserver( schedule );

	function refresh() {
		queued = false;
		const current = read();
		if ( ! current || ! current.language ) {
			return;
		}
		const found = applyCanvasLanguage(
			current.language,
			current.direction,
			root
		);
		// A new canvas, or the old one loading again, starts without them.
		if ( found && found !== frame ) {
			if ( frame ) {
				frame.removeEventListener( 'load', refresh );
			}
			frame = found;
			frame.addEventListener( 'load', refresh );
		}
		const canvasDocument = found && found.contentDocument;
		if (
			canvasDocument &&
			canvasDocument !== inner &&
			canvasDocument.documentElement
		) {
			inner = canvasDocument;
			innerObserver.disconnect();
			innerObserver.observe( canvasDocument.documentElement, {
				attributes: true,
				attributeFilter: [ 'lang', 'dir' ],
			} );
		}
	}

	observer.observe( root.body, { childList: true, subtree: true } );
	refresh();

	return {
		refresh,
		stop() {
			observer.disconnect();
			innerObserver.disconnect();
			if ( frame ) {
				frame.removeEventListener( 'load', refresh );
			}
		},
	};
}
