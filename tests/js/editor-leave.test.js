/**
 * Leaving the block editor from the Translations panel or the Translate
 * dialog: a post with unsaved changes is saved first with the editor's own
 * save, and a failed save keeps the person on the page.
 */
import { dispatch, resetEditor, setEditor } from '@wordpress/data';
import {
	hasUnsavedChanges,
	leavingLink,
	saveBeforeLeaving,
} from '../../assets/src/editor/leave';

afterEach( () => {
	resetEditor();
	dispatch.mockReset();
	dispatch.mockImplementation( () => ( {} ) );
} );

/**
 * A click on an element of a link.
 *
 * @param {Object} link  Attributes of the link.
 * @param {Object} event Fields of the click.
 * @return {Object} The click.
 */
function clickOn( link, event = {} ) {
	const anchor = document.createElement( 'a' );
	Object.keys( link ).forEach( ( name ) =>
		anchor.setAttribute( name, link[ name ] )
	);
	const inner = document.createElement( 'span' );
	anchor.appendChild( inner );
	document.body.appendChild( anchor );
	return {
		target: inner,
		button: 0,
		defaultPrevented: false,
		...event,
	};
}

test( 'a saved post leaves at once, without a save', async () => {
	const savePost = jest.fn();
	dispatch.mockImplementation( () => ( { savePost } ) );
	expect( hasUnsavedChanges() ).toBe( false );
	await expect( saveBeforeLeaving() ).resolves.toBeUndefined();
	expect( savePost ).not.toHaveBeenCalled();
} );

test( "unsaved changes are saved with the editor's own save before leaving", async () => {
	setEditor( { dirty: true } );
	const savePost = jest.fn( () => {
		setEditor( { dirty: false, succeeded: true } );
		return Promise.resolve();
	} );
	dispatch.mockImplementation( () => ( { savePost } ) );
	await expect( saveBeforeLeaving() ).resolves.toBeUndefined();
	expect( dispatch ).toHaveBeenCalledWith( 'core/editor' );
	expect( savePost ).toHaveBeenCalledTimes( 1 );
} );

test( 'a failed save keeps the page and says why', async () => {
	setEditor( { dirty: true } );
	const savePost = jest.fn( () => {
		setEditor( { succeeded: false } );
		return Promise.resolve();
	} );
	dispatch.mockImplementation( () => ( { savePost } ) );
	await expect( saveBeforeLeaving() ).rejects.toThrow(
		'Your changes could not be saved, so you are still on this page. Save the post, then try again.'
	);

	dispatch.mockImplementation( () => ( {
		savePost: () => Promise.reject( new Error( 'offline' ) ),
	} ) );
	await expect( saveBeforeLeaving() ).rejects.toThrow(
		'Your changes could not be saved'
	);
} );

test( 'only plain clicks on links that leave the page count', () => {
	expect(
		leavingLink( clickOn( { href: '/wp-admin/admin.php?page=x' } ) )
	).toContain( '/wp-admin/admin.php?page=x' );
	expect( leavingLink( clickOn( { href: '#more' } ) ) ).toBeNull();
	expect(
		leavingLink( clickOn( { href: '/x', target: '_blank' } ) )
	).toBeNull();
	expect(
		leavingLink( clickOn( { href: '/x' }, { metaKey: true } ) )
	).toBeNull();
	expect(
		leavingLink( clickOn( { href: '/x' }, { defaultPrevented: true } ) )
	).toBeNull();
	const plain = document.createElement( 'span' );
	expect( leavingLink( { target: plain, button: 0 } ) ).toBeNull();
} );
