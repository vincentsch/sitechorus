/**
 * Categories and tags of a post's own language in the classic editor, quick
 * edit and bulk edit: which of WordPress's requests name the post, and which
 * categories a post list shows in its forms.
 */
import { namePost, startPostTerms } from '../../assets/src/post-terms';

const TAXONOMIES = [ 'category', 'post_tag' ];
const CONFIG = {
	taxonomies: TAXONOMIES,
	main: 'en',
	terms: { de: [ 5, 6 ], fr: [ 9 ] },
};

/**
 * A category with those below it, as WordPress's checklist prints them.
 *
 * @param {number} id    Term ID.
 * @param {string} name  Name.
 * @param {string} below Markup of the categories below it.
 * @return {string} Markup.
 */
const item = ( id, name, below = '' ) =>
	`<li><label class="selectit"><input value="${ id }" type="checkbox" name="post_category[]"> ${ name }</label>${
		below ? `<ul class="children">${ below }</ul>` : ''
	}</li>`;

const CHECKLIST = `<ul class="cat-checklist category-checklist">
${ item( 1, 'Garden', item( 2, 'Beds' ) + item( 6, 'Beete' ) ) }${ item(
	5,
	'Garten'
) }${ item( 9, 'Jardin' ) }</ul>
<ul class="cat-checklist color-checklist">${ item( 30, 'Red' ) }</ul>`;

const row = ( id, language ) =>
	`<tr id="post-${ id }"><th class="check-column"><input type="checkbox" value="${ id }"></th><td><div data-sitechorus-language="${ language }"></div></td></tr>`;

/**
 * A post list with WordPress's inline editor, reduced to what it does to
 * the page.
 *
 * @return {Object} `inlineEdit`, `request( data )` and `shown( form )`.
 */
function postList() {
	document.body.innerHTML = `<table><tbody id="the-list">${ row(
		41,
		'de'
	) }${ row( 42, 'en' ) }${ row( 43, 'de' ) }</tbody></table>
<table><tbody><tr id="bulk-edit"><td><div id="bulk-titles"></div>${ CHECKLIST }</td></tr></tbody></table>`;

	const inlineEdit = {
		getId: ( element ) => element.closest( 'tr' ).id.split( '-' ).pop(),
		edit( id ) {
			const post = typeof id === 'object' ? this.getId( id ) : id;
			const form = document.createElement( 'tr' );
			form.id = `edit-${ post }`;
			form.innerHTML = `<td>${ CHECKLIST }<select name="sitechorus_language" disabled><option value="en">English</option><option value="de">German</option></select></td>`;
			document.getElementById( `post-${ post }` ).after( form );
			this.fill( form );
			return false;
		},
		setBulk() {
			this.fill( document.getElementById( 'bulk-edit' ) );
		},
		fill() {},
	};
	const prefilters = [];
	startPostTerms(
		{ ajaxPrefilter: ( filter ) => prefilters.push( filter ) },
		CONFIG,
		inlineEdit
	);

	return {
		inlineEdit,
		request: ( data ) => {
			const options = { data };
			prefilters.forEach( ( filter ) => filter( options ) );
			return options.data;
		},
		shown: ( form ) =>
			Array.from( document.querySelectorAll( `#${ form } li` ) )
				.filter( ( entry ) => ! entry.closest( '[hidden]' ) )
				.map( ( entry ) =>
					entry.querySelector( 'label' ).textContent.trim()
				),
	};
}

const SEARCH = 'action=ajax-tag-search&tax=post_tag&q=to';

test( 'requests for terms name the post, others stay as they are', () => {
	const post = { post: 41 };
	const named = '&sitechorus_post=41';
	expect( namePost( SEARCH, TAXONOMIES, post ) ).toBe( named );
	expect(
		namePost( 'action=get-tagcloud&tax=post_tag', TAXONOMIES, post )
	).toBe( named );
	expect(
		namePost( 'newcategory=X&action=add-category', TAXONOMIES, post )
	).toBe( named );
	expect(
		namePost( SEARCH, TAXONOMIES, { post: 41, language: 'de-at' } )
	).toBe( `${ named }&sitechorus_language=de-at` );

	expect( namePost( SEARCH, TAXONOMIES, null ) ).toBe( '' );
	expect( namePost( SEARCH, [ 'category' ], post ) ).toBe( '' );
	expect( namePost( 'action=add-color', TAXONOMIES, post ) ).toBe( '' );
	expect( namePost( 'action=add-meta', TAXONOMIES, post ) ).toBe( '' );
	expect( namePost( 'action=heartbeat', TAXONOMIES, post ) ).toBe( '' );
} );

test( 'the classic editor names its post', () => {
	const prefilters = [];
	startPostTerms(
		{ ajaxPrefilter: ( filter ) => prefilters.push( filter ) },
		{ taxonomies: TAXONOMIES, post: 41 },
		undefined
	);
	const options = { data: SEARCH };
	const upload = { data: new FormData() };
	prefilters[ 0 ]( options );
	prefilters[ 0 ]( upload );
	expect( options.data ).toBe( `${ SEARCH }&sitechorus_post=41` );
	expect( upload.data ).toBeInstanceOf( FormData );
} );

test( 'quick edit shows the categories of the language, the checked ones and their parents', () => {
	const { inlineEdit, request, shown } = postList();
	expect( request( SEARCH ) ).toBe( SEARCH );

	expect( inlineEdit.edit( document.querySelector( '#post-41 div' ) ) ).toBe(
		false
	);
	// "Garden" holds the German "Beete"; "Red" is of a taxonomy that is not translated.
	expect( shown( 'edit-41' ) ).toEqual( [
		'Garden',
		'Beete',
		'Garten',
		'Red',
	] );
	expect( request( SEARCH ) ).toBe( `${ SEARCH }&sitechorus_post=41` );

	inlineEdit.fill = ( form ) => {
		form.querySelector( 'input[value="9"]' ).checked = true;
	};
	inlineEdit.edit( 42 );
	expect( shown( 'edit-42' ) ).toEqual( [
		'Garden',
		'Beds',
		'Jardin',
		'Red',
	] );
	// Taking it off does not make it disappear.
	const jardin = document.querySelector( '#edit-42 input[value="9"]' );
	jardin.checked = false;
	jardin.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	expect( shown( 'edit-42' ) ).toContain( 'Jardin' );
} );

test( 'quick edit follows the language chosen in it', () => {
	const { inlineEdit, request, shown } = postList();
	inlineEdit.fill = ( form ) => {
		const select = form.querySelector( 'select' );
		select.disabled = false;
		select.value = 'en';
	};
	inlineEdit.edit( 42 );
	expect( shown( 'edit-42' ) ).toEqual( [ 'Garden', 'Beds', 'Red' ] );

	const select = document.querySelector( '#edit-42 select' );
	select.value = 'de';
	select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	expect( shown( 'edit-42' ) ).toEqual( [
		'Garden',
		'Beete',
		'Garten',
		'Red',
	] );
	expect( request( SEARCH ) ).toBe(
		`${ SEARCH }&sitechorus_post=42&sitechorus_language=de`
	);

	// Saved: WordPress draws the row again, and the form is opened once more.
	document.getElementById( 'edit-42' ).remove();
	document
		.querySelector( '#post-42 [data-sitechorus-language]' )
		.setAttribute( 'data-sitechorus-language', 'de' );
	inlineEdit.fill = () => {};
	inlineEdit.edit( 42 );
	expect( shown( 'edit-42' ) ).toEqual( [
		'Garden',
		'Beete',
		'Garten',
		'Red',
	] );
	expect( request( SEARCH ) ).toBe( `${ SEARCH }&sitechorus_post=42` );
} );

test( 'bulk edit shows one language only while all posts share it', () => {
	const { inlineEdit, request, shown } = postList();
	const check = ( ...ids ) =>
		document.querySelectorAll( '.check-column input' ).forEach( ( box ) => {
			box.checked = ids.includes( Number( box.value ) );
		} );

	check( 41, 42, 43 );
	inlineEdit.setBulk();
	expect( shown( 'bulk-edit' ) ).toHaveLength( 6 );
	expect( request( SEARCH ) ).toBe( SEARCH );

	// The English post is taken out of the list of titles.
	document.getElementById( 'bulk-titles' ).innerHTML =
		'<button class="ntdelbutton" type="button"></button>';
	check( 41, 43 );
	document.querySelector( '.ntdelbutton' ).click();
	expect( shown( 'bulk-edit' ) ).toEqual( [
		'Garden',
		'Beete',
		'Garten',
		'Red',
	] );
	expect( request( SEARCH ) ).toBe( `${ SEARCH }&sitechorus_post=41` );

	// Opened again for posts of two languages, every category is back.
	check( 41, 42 );
	inlineEdit.setBulk();
	expect( shown( 'bulk-edit' ) ).toHaveLength( 6 );
} );
