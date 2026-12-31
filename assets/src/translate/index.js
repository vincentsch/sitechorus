/**
 * The Translate dialog on every SiteChorus screen. Links marked
 * `data-sitechorus-translate` (JSON: `selection`, `editions`, `title`,
 * `change`, `from`) open it in place; without JavaScript they lead to the
 * dialog's page (`sitechorus-translations&view=translate&…`). Other places
 * open it with `window.sitechorus.translate.open( request )`.
 *
 * Back from connecting UnSpar, the page's configuration carries `resume`
 * (the dialog stored when "Connect UnSpar" was clicked): the dialog
 * reopens by itself with the same selection and options and UnSpar
 * chosen, and the address loses its `resume` argument, so reloading the
 * page does not ask again.
 *
 * "Retry" on a failed line of a finished run opens the dialog again for
 * that run's failed items, with its source and options.
 *
 * "Run in the background" closes the dialog and leaves a notice under the
 * screen's header: "Translating 12 items. Follow it under Jobs." When the
 * dialog copied or started anything, closing it sends the
 * `sitechorus-translated` event, so lists redraw their chips. Closed after
 * a finished run or copy on a SiteChorus screen, the screen behind it
 * reloads, keeping its scroll position, so its counts (the checklist, the
 * hidden languages' cards, the Translations chips, the decisions of side by
 * side) are current; the notice that reports the result gets the focus.
 */
import { createRoot } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { TranslateDialog } from './dialog';
import { resumeRequest, runningPhrase } from './logic';

/**
 * The configuration the page printed.
 *
 * @return {Object} Configuration.
 */
function config() {
	return (
		window.sitechorusTranslateConfig || {
			editions: {},
			choices: { source: '', status: {} },
			directCopies: 20,
			urls: {},
		}
	);
}

/**
 * Announces a sentence in the screen's live region.
 *
 * @param {string} message Sentence.
 */
function announce( message ) {
	const region = document.querySelector( '[data-sitechorus-live]' );
	if ( region ) {
		region.textContent = '';
		window.setTimeout( () => {
			region.textContent = message;
		}, 50 );
	}
}

/**
 * The notice under the header after "Run in the background".
 *
 * @param {Object} job The run.
 */
export function backgroundNotice( job ) {
	const urls = config().urls;
	const total = job.progress ? job.progress.total : 0;
	const sentence = sprintf(
		/* translators: %s: What is translated, such as "22 posts". */
		__( 'Translating %s.', 'sitechorus' ),
		runningPhrase( job.estimate || null, total )
	);

	// In the block editor the notice joins the editor's own notices.
	const data = window.wp && window.wp.data;
	if (
		data &&
		data.select( 'core/editor' ) &&
		data.dispatch( 'core/notices' )
	) {
		data.dispatch( 'core/notices' ).createNotice( 'info', sentence, {
			type: 'snackbar',
			actions: [
				{
					label: __( 'Follow it under Jobs', 'sitechorus' ),
					url: ( urls.job || '' ) + job.id,
				},
			],
		} );
		return;
	}

	const notice = document.createElement( 'div' );
	notice.className = 'notice notice-info sitechorus-notice';
	const paragraph = document.createElement( 'p' );
	paragraph.textContent = sentence + ' ';
	const link = document.createElement( 'a' );
	link.href = ( urls.job || '' ) + job.id;
	link.textContent = __( 'Follow it under Jobs', 'sitechorus' );
	paragraph.appendChild( link );
	paragraph.appendChild( document.createTextNode( '.' ) );
	notice.appendChild( paragraph );

	// SiteChorus screens, then WordPress's own (lists, the classic editor).
	const end =
		document.querySelector( '.sitechorus-admin .wp-header-end' ) ||
		document.querySelector( '.wrap .wp-header-end' );
	if ( end && end.parentNode ) {
		end.parentNode.insertBefore( notice, end.nextSibling );
	} else {
		document.body.prepend( notice );
	}
	announce( `${ sentence } ${ link.textContent }.` );
}

const AFTER_RUN = 'sitechorus-after-run';

/**
 * Whether closing the dialog after a finished run reloads the screen
 * behind it: SiteChorus's own screens, never the block editor, which may
 * hold unsaved changes.
 *
 * @return {boolean} Whether to reload.
 */
export function reloadsAfterRun() {
	const data = window.wp && window.wp.data;
	if ( data && data.select && data.select( 'core/editor' ) ) {
		return false;
	}
	return Boolean( document.querySelector( '.sitechorus-admin' ) );
}

/**
 * Reload the screen behind the dialog after a finished run, remembering
 * the scroll position and the result for the reloaded page.
 *
 * @param {string} sentence What the run or copy did.
 * @return {boolean} Whether the page reloads.
 */
export function reloadAfterRun( sentence ) {
	if ( ! reloadsAfterRun() ) {
		return false;
	}
	try {
		window.sessionStorage.setItem(
			AFTER_RUN,
			JSON.stringify( {
				url: window.location.href,
				scroll: window.scrollY,
				sentence,
			} )
		);
	} catch {
		// Without storage the page still reloads, without the notice.
	}
	window.location.reload();
	return true;
}

/**
 * After the reload a finished run asked for: scroll back to where the
 * person was and put the result in a notice under the header, with the
 * focus on it.
 *
 * @return {boolean} Whether a notice was shown.
 */
export function restoreAfterRun() {
	let stored = null;
	try {
		stored = JSON.parse(
			window.sessionStorage.getItem( AFTER_RUN ) || 'null'
		);
		window.sessionStorage.removeItem( AFTER_RUN );
	} catch {
		return false;
	}
	if ( ! stored || stored.url !== window.location.href ) {
		return false;
	}
	window.scrollTo( 0, Number( stored.scroll ) || 0 );
	if ( ! stored.sentence ) {
		return false;
	}
	const notice = document.createElement( 'div' );
	// `inline`: WordPress moves every other notice under the header on load, which would take the focus away.
	notice.className = 'notice notice-success inline sitechorus-notice';
	notice.setAttribute( 'tabindex', '-1' );
	notice.setAttribute( 'data-sitechorus-run-result', '' );
	const paragraph = document.createElement( 'p' );
	paragraph.textContent = stored.sentence;
	notice.appendChild( paragraph );
	const end = document.querySelector( '.sitechorus-admin .wp-header-end' );
	if ( end && end.parentNode ) {
		end.parentNode.insertBefore( notice, end.nextSibling );
	} else {
		document.body.prepend( notice );
	}
	notice.focus( { preventScroll: true } );
	announce( stored.sentence );
	return true;
}

/**
 * Opens the Translate dialog.
 *
 * @param {Object}      request The selection and languages, as `data-sitechorus-translate` carries them.
 * @param {HTMLElement} opener  The element that opened it, which gets the focus back.
 */
export function open( request, opener = null ) {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );
	const onClose = ( job, changed = false, finished = '' ) => {
		root.unmount();
		container.remove();
		if ( job ) {
			backgroundNotice( job );
		}
		// A finished run changed what the screen behind shows: make it current.
		if ( changed && ! job && finished && reloadAfterRun( finished ) ) {
			return;
		}
		if ( changed ) {
			document.dispatchEvent(
				new window.CustomEvent( 'sitechorus-translated' )
			);
		}
		if ( opener && opener.isConnected ) {
			opener.focus();
		}
	};
	let opened = 0;
	// "Retry" on a failed line opens the dialog again for the run's failed items.
	const show = ( shown ) => {
		opened++;
		root.render(
			<TranslateDialog
				key={ opened }
				request={ shown }
				config={ config() }
				onClose={ onClose }
				onRetry={ show }
			/>
		);
	};
	show( request );
}

/**
 * Reopens the dialog that was open before connecting UnSpar, if any.
 *
 * @return {boolean} Whether a dialog reopened.
 */
export function resume() {
	const request = resumeRequest( config() );
	if ( ! request ) {
		return false;
	}
	try {
		const url = new window.URL( window.location.href );
		url.searchParams.delete( 'resume' );
		url.searchParams.delete( 'sitechorus_resume' );
		window.history.replaceState( window.history.state, '', url.toString() );
	} catch {
		// The address stays as it is; the stored dialog was used already.
	}
	open( request );
	return true;
}

/**
 * Opens the dialog for clicks on marked links.
 */
export function start() {
	document.addEventListener( 'click', ( event ) => {
		const opener = event.target.closest( '[data-sitechorus-translate]' );
		if (
			! opener ||
			event.defaultPrevented ||
			event.button !== 0 ||
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey
		) {
			return;
		}
		let request;
		try {
			request = JSON.parse(
				opener.getAttribute( 'data-sitechorus-translate' ) || ''
			);
		} catch {
			return;
		}
		if ( ! request || ! request.selection ) {
			return;
		}
		event.preventDefault();
		open( request, opener );
	} );
}

if ( typeof document !== 'undefined' && ! window.sitechorusTranslateStarted ) {
	window.sitechorusTranslateStarted = true;
	window.sitechorus = window.sitechorus || {};
	window.sitechorus.translate = { open };
	start();
	if ( ! resume() ) {
		// After WordPress has moved the page's notices under the header (which would take the focus away).
		if ( document.readyState === 'complete' ) {
			restoreAfterRun();
		} else {
			window.addEventListener( 'load', () => restoreAfterRun(), {
				once: true,
			} );
		}
	}
}
