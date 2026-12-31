/**
 * A stand-in for @wordpress/data in the Jest tests (WordPress loads the
 * real package as `wp.data`). It has one store, `core/editor`, whose
 * answers a test sets with `data.setEditor( { saving: true } )`; that also
 * tells the subscribers and redraws `useSelect`, as a store change does.
 * `actions.receiveEntityRecords` records what the `core` store was told.
 */
const { useEffect, useReducer } = require( '@wordpress/element' );

const DEFAULTS = {
	postId: 41,
	postType: 'post',
	isNew: false,
	status: 'publish',
	saving: false,
	autosaving: false,
	succeeded: true,
	dirty: false,
	saved: {},
};
let editor = { ...DEFAULTS };
const listeners = new Set();

const editorSelectors = {
	isEditedPostNew: () => editor.isNew,
	getCurrentPostAttribute: ( name ) =>
		name === 'status' ? editor.status : editor.saved[ name ],
	getCurrentPostId: () => editor.postId,
	getCurrentPostType: () => editor.postType,
	isSavingPost: () => editor.saving,
	isAutosavingPost: () => editor.saving && editor.autosaving,
	didPostSaveRequestSucceed: () => editor.succeeded,
	didPostSaveRequestFail: () => ! editor.succeeded,
	isEditedPostDirty: () => editor.dirty,
	isEditorPanelOpened: () => false,
};

function select( store ) {
	return store === 'core/editor' ? editorSelectors : undefined;
}

const actions = { receiveEntityRecords: jest.fn() };
const dispatch = jest.fn( () => actions );

function subscribe( listener ) {
	listeners.add( listener );
	return () => listeners.delete( listener );
}

function useSelect( map ) {
	const [ , redraw ] = useReducer( ( count ) => count + 1, 0 );
	useEffect( () => subscribe( redraw ), [] );
	return map( select );
}

/**
 * Changes the editor's state and tells the subscribers.
 *
 * @param {Object} changes Fields of DEFAULTS.
 */
function setEditor( changes ) {
	editor = { ...editor, ...changes };
	listeners.forEach( ( listener ) => listener() );
}

function resetEditor() {
	editor = { ...DEFAULTS };
}

module.exports = {
	actions,
	dispatch,
	select,
	subscribe,
	useSelect,
	setEditor,
	resetEditor,
	subscribers: () => listeners.size,
};
