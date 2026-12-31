/**
 * Leaving the block editor without losing an edit: before the panel (or
 * the Translate dialog's "Connect UnSpar") takes the person to another
 * page, a post with unsaved changes is saved with the editor's own save,
 * the same as its Save or Update button. Nothing is written in the
 * background: if the save fails, the page is not left.
 */
import { dispatch, select } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

/**
 * Whether the post in the editor has changes that are not saved.
 *
 * @return {boolean} Whether a save is needed before leaving.
 */
export function hasUnsavedChanges() {
	const editor = select( 'core/editor' );
	return Boolean(
		editor && editor.isEditedPostDirty && editor.isEditedPostDirty()
	);
}

/**
 * The sentence of a save that did not work, so the page was not left.
 *
 * @return {string} Sentence.
 */
export function saveFailedSentence() {
	return __(
		'Your changes could not be saved, so you are still on this page. Save the post, then try again.',
		'sitechorus'
	);
}

/**
 * Saves the post when it has unsaved changes; resolves when it may be
 * left, and rejects with the sentence to show when the save failed.
 *
 * @return {Promise<void>} Settles once the post is saved (or needed no save).
 */
export async function saveBeforeLeaving() {
	if ( ! hasUnsavedChanges() ) {
		return;
	}
	try {
		await dispatch( 'core/editor' ).savePost();
	} catch {
		throw new Error( saveFailedSentence() );
	}
	const editor = select( 'core/editor' );
	if (
		( editor.didPostSaveRequestFail && editor.didPostSaveRequestFail() ) ||
		hasUnsavedChanges()
	) {
		throw new Error( saveFailedSentence() );
	}
}

/**
 * The link a click follows away from the page in the same tab, or null
 * for a click that stays (another tab, a modifier key, a link to a part
 * of this page, or a click someone else handled).
 *
 * @param {MouseEvent} event Click.
 * @return {string|null} Address.
 */
export function leavingLink( event ) {
	if (
		event.defaultPrevented ||
		event.button !== 0 ||
		event.metaKey ||
		event.ctrlKey ||
		event.shiftKey ||
		event.altKey
	) {
		return null;
	}
	const link =
		event.target && event.target.closest
			? event.target.closest( 'a[href]' )
			: null;
	if ( ! link || ( link.target && link.target !== '_self' ) ) {
		return null;
	}
	const href = link.getAttribute( 'href' ) || '';
	if ( ! href || href.startsWith( '#' ) ) {
		return null;
	}
	return link.href;
}
