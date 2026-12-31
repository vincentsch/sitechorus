/**
 * Settings and the profile with JavaScript: "Copy" puts the new token on
 * the clipboard from its one field and announces it, and "Add a term" and
 * "Add a field" add rows from their templates with fresh indexes.
 */
import {
	addRow,
	copyField,
	enhanceSettings,
	ROW_INDEX,
} from '../../assets/src/admin/settings';

const TOKEN = 'sc_pat_' + 'a'.repeat( 43 );

const PAGE = `
<div class="wrap sitechorus-admin">
<div class="sc-callout sc-callout--ok sitechorus-new-token" data-sitechorus-new-token>
<p>Copy it now. SiteChorus cannot show it again.</p>
<div class="sc-row"><label for="sitechorus-new-token">Personal access token</label>
<input type="text" id="sitechorus-new-token" class="sitechorus-token code" readonly="readonly" value="${ TOKEN }" data-sitechorus-copy-source />
<button type="button" class="button" data-sitechorus-copy="sitechorus-new-token" hidden>Copy</button></div></div>
<form>
<table id="sitechorus-glossary-rows" data-sitechorus-next-row="3"><tbody>
<tr data-sitechorus-settings-row><td><input id="sitechorus-glossary-0-term" name="glossary[0][term]" /></td></tr>
<tr data-sitechorus-settings-row><td><input id="sitechorus-glossary-1-term" name="glossary[1][term]" /></td></tr>
<tr data-sitechorus-settings-row><td><input id="sitechorus-glossary-2-term" name="glossary[2][term]" /></td></tr>
</tbody></table>
<template id="sitechorus-glossary-template"><tr data-sitechorus-settings-row><td><label class="screen-reader-text" for="sitechorus-glossary-${ ROW_INDEX }-term">Term</label><input type="text" id="sitechorus-glossary-${ ROW_INDEX }-term" name="glossary[${ ROW_INDEX }][term]" value="" /></td><td><input type="text" id="sitechorus-glossary-${ ROW_INDEX }-de" name="glossary[${ ROW_INDEX }][translations][de]" value="" lang="de" /></td></tr></template>
<div class="sc-actions-bar"><button type="button" class="button" data-sitechorus-add-row="sitechorus-glossary-template" data-sitechorus-rows-target="sitechorus-glossary-rows" hidden>Add a term</button><button type="submit">Save</button></div>
</form>
<form>
<table id="sitechorus-fields-rows" data-sitechorus-next-row="1"><tbody>
<tr data-sitechorus-settings-row><td><input id="sitechorus-meta-0-key" name="meta[0][key]" /></td></tr>
</tbody></table>
<template id="sitechorus-fields-template"><tr data-sitechorus-settings-row><td><input type="text" id="sitechorus-meta-${ ROW_INDEX }-key" name="meta[${ ROW_INDEX }][key]" /></td><td><fieldset><label for="sitechorus-meta-${ ROW_INDEX }-copy"><input type="radio" id="sitechorus-meta-${ ROW_INDEX }-copy" name="meta[${ ROW_INDEX }][choice]" value="copy" /> Copy to translations</label></fieldset></td></tr></template>
<div><button type="button" data-sitechorus-add-row="sitechorus-fields-template" data-sitechorus-rows-target="sitechorus-fields-rows" hidden>Add a field</button></div>
</form>
</div>`;

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

describe( 'Settings', () => {
	let announced;

	beforeEach( () => {
		document.body.innerHTML = PAGE;
		announced = [];
	} );

	afterEach( () => {
		delete window.navigator.clipboard;
		delete document.execCommand;
	} );

	test( 'the new token is selected and Copy puts it on the clipboard', async () => {
		const written = [];
		Object.defineProperty( window.navigator, 'clipboard', {
			configurable: true,
			value: {
				writeText: ( text ) => {
					written.push( text );
					return Promise.resolve();
				},
			},
		} );

		enhanceSettings( document, ( message ) => announced.push( message ) );

		const field = document.getElementById( 'sitechorus-new-token' );
		const copy = document.querySelector( '[data-sitechorus-copy]' );

		expect( copy.hidden ).toBe( false );
		expect( document.activeElement ).toBe( field );
		expect( field.selectionStart ).toBe( 0 );
		expect( field.selectionEnd ).toBe( TOKEN.length );

		copy.click();
		await flush();

		expect( written ).toEqual( [ TOKEN ] );
		expect( announced ).toEqual( [ 'Copied.' ] );
		expect( document.body.innerHTML.split( TOKEN ).length - 1 ).toBe( 1 );
	} );

	test( 'without the Clipboard API Copy selects the field and copies it', async () => {
		document.execCommand = jest.fn( () => true );

		const field = document.getElementById( 'sitechorus-new-token' );
		expect( await copyField( field ) ).toBe( true );
		expect( document.execCommand ).toHaveBeenCalledWith( 'copy' );

		document.execCommand = jest.fn( () => {
			throw new Error( 'Not allowed.' );
		} );
		enhanceSettings( document, ( message ) => announced.push( message ) );
		document.querySelector( '[data-sitechorus-copy]' ).click();
		await flush();

		expect( announced ).toEqual( [
			'Select the token and copy it with your keyboard.',
		] );
	} );

	test( 'Add a term adds an empty row with the next index and focuses it', () => {
		enhanceSettings( document, ( message ) => announced.push( message ) );

		const add = document.querySelector(
			'[data-sitechorus-add-row="sitechorus-glossary-template"]'
		);
		expect( add.hidden ).toBe( false );

		add.click();
		add.click();

		const rows = document.querySelectorAll(
			'#sitechorus-glossary-rows tbody tr'
		);
		expect( rows ).toHaveLength( 5 );
		expect(
			rows[ 3 ].querySelector( 'input' ).getAttribute( 'name' )
		).toBe( 'glossary[3][term]' );
		expect(
			rows[ 3 ].querySelectorAll( 'input' )[ 1 ].getAttribute( 'name' )
		).toBe( 'glossary[3][translations][de]' );
		expect( rows[ 4 ].querySelector( 'label' ).getAttribute( 'for' ) ).toBe(
			'sitechorus-glossary-4-term'
		);
		expect( document.activeElement.id ).toBe(
			'sitechorus-glossary-4-term'
		);
		expect(
			document
				.getElementById( 'sitechorus-glossary-rows' )
				.getAttribute( 'data-sitechorus-next-row' )
		).toBe( '5' );
		expect( announced ).toEqual( [
			'Added an empty row.',
			'Added an empty row.',
		] );
		expect(
			document.querySelectorAll(
				'#sitechorus-glossary-rows [name*="ROWINDEX"]'
			)
		).toHaveLength( 0 );
	} );

	test( 'Add a field adds a row with its own choice', () => {
		enhanceSettings( document, () => {} );
		document
			.querySelector(
				'[data-sitechorus-add-row="sitechorus-fields-template"]'
			)
			.click();

		const row = document.querySelectorAll(
			'#sitechorus-fields-rows tbody tr'
		)[ 1 ];
		expect( row.querySelector( 'input[type="text"]' ).name ).toBe(
			'meta[1][key]'
		);
		expect( row.querySelector( 'input[type="radio"]' ).name ).toBe(
			'meta[1][choice]'
		);
		expect( row.querySelector( 'label' ).getAttribute( 'for' ) ).toBe(
			'sitechorus-meta-1-copy'
		);
	} );

	test( 'enhancing twice adds one row per click', () => {
		enhanceSettings( document, () => {} );
		enhanceSettings( document, () => {} );
		document
			.querySelector(
				'[data-sitechorus-add-row="sitechorus-glossary-template"]'
			)
			.click();

		expect(
			document.querySelectorAll( '#sitechorus-glossary-rows tbody tr' )
		).toHaveLength( 4 );
	} );

	test( 'an empty glossary shows its table with the first row, and Add a term no longer submits', () => {
		document.body.innerHTML = `
<form class="sitechorus-admin">
<p data-sitechorus-rows-empty="sitechorus-glossary-rows">No terms yet.</p>
<table id="sitechorus-glossary-rows" data-sitechorus-next-row="0" hidden><tbody></tbody></table>
<template id="sitechorus-glossary-template"><tr><td><input type="text" id="sitechorus-glossary-${ ROW_INDEX }-term" name="glossary[${ ROW_INDEX }][term]" /></td></tr></template>
<button type="submit" name="sitechorus_add_term" value="1" data-sitechorus-add-row="sitechorus-glossary-template" data-sitechorus-rows-target="sitechorus-glossary-rows">Add a term</button>
</form>`;
		const submitted = jest.fn( ( event ) => event.preventDefault() );
		document
			.querySelector( 'form' )
			.addEventListener( 'submit', submitted );

		enhanceSettings( document, () => {} );
		const add = document.querySelector( '[data-sitechorus-add-row]' );
		expect( add.type ).toBe( 'button' );
		add.click();

		const table = document.getElementById( 'sitechorus-glossary-rows' );
		expect( submitted ).not.toHaveBeenCalled();
		expect( table.hidden ).toBe( false );
		expect(
			document.querySelector( '[data-sitechorus-rows-empty]' )
		).toBeNull();
		expect( document.activeElement.name ).toBe( 'glossary[0][term]' );
	} );

	test( 'a button without its template adds nothing', () => {
		document.body.innerHTML =
			'<button data-sitechorus-add-row="missing" data-sitechorus-rows-target="missing">Add</button>';
		expect( addRow( document.querySelector( 'button' ) ) ).toBeNull();
	} );
} );
